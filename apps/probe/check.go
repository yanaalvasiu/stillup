package main

import (
	"context"
	"crypto/tls"
	"errors"
	"net"
	"net/http"
	"net/http/httptrace"
	"net/netip"
	"net/url"
	"sync"
	"syscall"
	"time"
)

const (
	maxRedirects   = 5
	defaultTimeout = 10 * time.Second
	maxTimeout     = 30 * time.Second
)

var (
	errBlocked   = errors.New("destination not allowed")
	errRedirects = errors.New("too many redirects")
)

// Job is one leased check. It mirrors packages/contracts/openapi.yaml (/probes/jobs).
type Job struct {
	RunID          string    `json:"run_id"`
	Attempt        int       `json:"attempt"`
	URL            string    `json:"url"`
	Method         string    `json:"method"`
	TimeoutMS      int       `json:"timeout_ms"`
	StatusMin      int       `json:"status_min"`
	StatusMax      int       `json:"status_max"`
	LeaseExpiresAt time.Time `json:"lease_expires_at"`
}

// Result mirrors /probes/results. Outcome "unknown" means the check could not run
// (blocked or invalid job); it is never target downtime.
type Result struct {
	RunID      string    `json:"run_id"`
	Attempt    int       `json:"attempt"`
	Outcome    string    `json:"outcome"` // up | down | unknown
	ErrorClass string    `json:"error_class,omitempty"`
	StatusCode int       `json:"status_code,omitempty"`
	ObservedAt time.Time `json:"observed_at"`
	DNSMS      int       `json:"dns_ms"`
	ConnectMS  int       `json:"connect_ms"`
	TLSMS      int       `json:"tls_ms"`
	TTFBMS     int       `json:"ttfb_ms"`
	TotalMS    int       `json:"total_ms"`
}

type Checker struct{ hc *http.Client }

// newChecker builds the only HTTP client that talks to monitored targets.
// allow runs on the resolved ip:port of every connection attempt, so DNS rebinding,
// redirects and IPv6/mapped tricks all hit the same gate. Production passes public.
func newChecker(allow func(netip.Addr) bool) *Checker {
	d := &net.Dialer{ControlContext: func(_ context.Context, _, address string, _ syscall.RawConn) error {
		ap, err := netip.ParseAddrPort(address)
		if err != nil || !allow(ap.Addr()) {
			return errBlocked
		}
		return nil
	}}
	// Proxy is nil on purpose: no proxy env bypass. No keep-alive: every check dials fresh,
	// so DNS/connect/TLS timings are real and a deleted record cannot hide behind a pooled conn.
	tr := &http.Transport{DialContext: d.DialContext, DisableKeepAlives: true, TLSHandshakeTimeout: 10 * time.Second}
	return &Checker{hc: &http.Client{Transport: tr, CheckRedirect: func(r *http.Request, via []*http.Request) error {
		if len(via) >= maxRedirects {
			return errRedirects
		}
		if (r.URL.Scheme != "http" && r.URL.Scheme != "https") || r.URL.User != nil {
			return errBlocked
		}
		return nil
	}}}
}

// Run executes one check. It returns nil when ctx was cancelled (probe shutting down):
// the lease then expires and Laravel marks the run unknown.
func (c *Checker) Run(ctx context.Context, j Job) *Result {
	start := time.Now()
	res := &Result{RunID: j.RunID, Attempt: j.Attempt, ObservedAt: start.UTC()}
	method := j.Method
	if method == "" {
		method = http.MethodGet
	}
	u, err := url.Parse(j.URL)
	if err != nil || (u.Scheme != "http" && u.Scheme != "https") || u.Host == "" || u.User != nil ||
		(method != http.MethodGet && method != http.MethodHead) {
		res.Outcome, res.ErrorClass = "unknown", "invalid"
		return res
	}
	timeout := time.Duration(j.TimeoutMS) * time.Millisecond
	if timeout <= 0 {
		timeout = defaultTimeout
	}
	cctx, cancel := context.WithTimeout(ctx, min(timeout, maxTimeout))
	defer cancel()

	tm := &timings{}
	req, _ := http.NewRequestWithContext(httptrace.WithClientTrace(cctx, tm.trace()), method, j.URL, nil)
	req.Header.Set("User-Agent", "stillup-probe/0.1")
	resp, err := c.hc.Do(req)
	res.TotalMS = ms(time.Since(start))
	tm.fill(res, start)
	if err != nil {
		if ctx.Err() != nil {
			return nil
		}
		res.Outcome, res.ErrorClass = classify(err, tm)
		return res
	}
	resp.Body.Close() // headers are enough until body assertions exist
	res.StatusCode = resp.StatusCode
	lo, hi := j.StatusMin, j.StatusMax
	if lo == 0 || hi == 0 {
		lo, hi = 200, 299
	}
	if resp.StatusCode >= lo && resp.StatusCode <= hi {
		res.Outcome = "up"
	} else {
		res.Outcome, res.ErrorClass = "down", "status"
	}
	return res
}

func classify(err error, tm *timings) (outcome, class string) {
	var dnsErr *net.DNSError
	switch {
	case errors.Is(err, errBlocked):
		return "unknown", "blocked"
	case errors.Is(err, errRedirects):
		return "down", "redirect"
	case errors.Is(err, context.DeadlineExceeded):
		return "down", "timeout"
	case errors.As(err, &dnsErr):
		return "down", "dns"
	case tm.tlsFailed():
		return "down", "tls"
	}
	return "down", "connect"
}

// timings records httptrace marks. Callbacks can run on dialer goroutines, hence the mutex.
// With redirects, dns/connect/tls describe the last hop; ttfb and total span the whole check.
type timings struct {
	mu                                      sync.Mutex
	dns0, dns1, con0, con1, tls0, tls1, ttf time.Time
	tlsErr                                  error
}

func (t *timings) trace() *httptrace.ClientTrace {
	mark := func(p *time.Time) { t.mu.Lock(); *p = time.Now(); t.mu.Unlock() }
	return &httptrace.ClientTrace{
		DNSStart:             func(httptrace.DNSStartInfo) { mark(&t.dns0) },
		DNSDone:              func(httptrace.DNSDoneInfo) { mark(&t.dns1) },
		ConnectStart:         func(_, _ string) { mark(&t.con0) },
		ConnectDone:          func(_, _ string, _ error) { mark(&t.con1) },
		TLSHandshakeStart:    func() { mark(&t.tls0) },
		TLSHandshakeDone:     func(_ tls.ConnectionState, err error) { mark(&t.tls1); t.mu.Lock(); t.tlsErr = err; t.mu.Unlock() },
		GotFirstResponseByte: func() { mark(&t.ttf) },
	}
}

func (t *timings) tlsFailed() bool { t.mu.Lock(); defer t.mu.Unlock(); return t.tlsErr != nil }

func (t *timings) fill(r *Result, start time.Time) {
	t.mu.Lock()
	defer t.mu.Unlock()
	r.DNSMS, r.ConnectMS, r.TLSMS = span(t.dns0, t.dns1), span(t.con0, t.con1), span(t.tls0, t.tls1)
	if !t.ttf.IsZero() {
		r.TTFBMS = ms(t.ttf.Sub(start))
	}
}

func span(a, b time.Time) int {
	if a.IsZero() || b.IsZero() {
		return 0
	}
	return ms(b.Sub(a))
}

func ms(d time.Duration) int { return int(d.Milliseconds()) }
