package main

import (
	"context"
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"net/netip"
	"sync"
	"sync/atomic"
	"testing"
	"time"
)

func allowAll(netip.Addr) bool { return true }

func status(code int) *httptest.Server {
	return httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) { w.WriteHeader(code) }))
}

func run1(c *Checker, j Job) *Result {
	if j.TimeoutMS == 0 {
		j.TimeoutMS = 2000
	}
	return c.Run(context.Background(), j)
}

func TestOutcomes(t *testing.T) {
	ok, bad := status(200), status(503)
	defer ok.Close()
	defer bad.Close()
	tlsSrv := httptest.NewTLSServer(http.HandlerFunc(func(http.ResponseWriter, *http.Request) {}))
	defer tlsSrv.Close()
	slow := httptest.NewServer(http.HandlerFunc(func(http.ResponseWriter, *http.Request) { time.Sleep(time.Second) }))
	defer slow.Close()
	closed := status(200)
	closed.Close()
	loop := httptest.NewServer(nil)
	loop.Config.Handler = http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) { http.Redirect(w, r, loop.URL, 302) })
	defer loop.Close()

	c := newChecker(allowAll)
	for _, tc := range []struct {
		name, outcome, class string
		job                  Job
	}{
		{"up", "up", "", Job{URL: ok.URL}},
		{"head", "up", "", Job{URL: ok.URL, Method: "HEAD"}},
		{"status", "down", "status", Job{URL: bad.URL}},
		{"custom range", "up", "", Job{URL: bad.URL, StatusMin: 500, StatusMax: 599}},
		{"tls", "down", "tls", Job{URL: tlsSrv.URL}},
		{"timeout", "down", "timeout", Job{URL: slow.URL, TimeoutMS: 100}},
		{"connect", "down", "connect", Job{URL: closed.URL}},
		{"redirects", "down", "redirect", Job{URL: loop.URL}},
		{"dns", "down", "dns", Job{URL: "http://no-such-host.invalid"}},
		{"userinfo", "unknown", "invalid", Job{URL: "http://u:p@example.com"}},
		{"scheme", "unknown", "invalid", Job{URL: "file:///etc/passwd"}},
		{"method", "unknown", "invalid", Job{URL: ok.URL, Method: "POST"}},
	} {
		r := run1(c, tc.job)
		if r.Outcome != tc.outcome || r.ErrorClass != tc.class {
			t.Errorf("%s: got %s/%s, want %s/%s", tc.name, r.Outcome, r.ErrorClass, tc.outcome, tc.class)
		}
	}
}

// The real guard must refuse a loopback target, and report it as unknown, not down.
func TestGuardWired(t *testing.T) {
	srv := status(200)
	defer srv.Close()
	r := run1(newChecker(public), Job{URL: srv.URL})
	if r.Outcome != "unknown" || r.ErrorClass != "blocked" {
		t.Fatalf("got %s/%s", r.Outcome, r.ErrorClass)
	}
}

// Every redirect hop is gated: only the first server's ip:port is allowed.
func TestRedirectRevalidated(t *testing.T) {
	var hit atomic.Bool
	second := httptest.NewServer(http.HandlerFunc(func(http.ResponseWriter, *http.Request) { hit.Store(true) }))
	defer second.Close()
	first := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) { http.Redirect(w, r, second.URL, 302) }))
	defer first.Close()
	// Both servers share 127.0.0.1, so allow only the first dial; the redirect hop must be refused.
	var dials atomic.Int32
	c := newChecker(func(netip.Addr) bool { return dials.Add(1) == 1 })
	r := run1(c, Job{URL: first.URL})
	if r.ErrorClass != "blocked" || hit.Load() {
		t.Fatalf("redirect not blocked: %+v hit=%v", r, hit.Load())
	}
}

func TestShutdownPostsNothing(t *testing.T) {
	slow := httptest.NewServer(http.HandlerFunc(func(http.ResponseWriter, *http.Request) { time.Sleep(time.Second) }))
	defer slow.Close()
	ctx, cancel := context.WithCancel(context.Background())
	time.AfterFunc(50*time.Millisecond, cancel)
	if r := newChecker(allowAll).Run(ctx, Job{URL: slow.URL, TimeoutMS: 5000}); r != nil {
		t.Fatalf("want nil result on shutdown, got %+v", r)
	}
}

func TestAPILeaseAndAuth(t *testing.T) {
	var gotAuth, gotQuery string
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		gotAuth, gotQuery = r.Header.Get("Authorization"), r.URL.RawQuery
		w.Write([]byte(`{"data":[{"run_id":"r1","attempt":1,"url":"http://x"}]}`))
	}))
	defer srv.Close()
	jobs, err := newAPI(srv.URL, "tok").Lease(context.Background(), 3)
	if err != nil || len(jobs) != 1 || jobs[0].RunID != "r1" {
		t.Fatalf("jobs=%v err=%v", jobs, err)
	}
	if gotAuth != "Bearer tok" || gotQuery != "max=3&wait=20" {
		t.Fatalf("auth=%q query=%q", gotAuth, gotQuery)
	}
}

func TestAPIDoesNotFollowRedirects(t *testing.T) {
	var leaked atomic.Bool
	other := httptest.NewServer(http.HandlerFunc(func(http.ResponseWriter, *http.Request) { leaked.Store(true) }))
	defer other.Close()
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) { http.Redirect(w, r, other.URL, 302) }))
	defer srv.Close()
	if _, err := newAPI(srv.URL, "tok").Lease(context.Background(), 1); err == nil || leaked.Load() {
		t.Fatalf("err=%v leaked=%v", err, leaked.Load())
	}
}

func TestPostRetries(t *testing.T) {
	for _, tc := range []struct {
		name  string
		codes []int
		calls int
		fails bool
	}{
		{"5xx then ok", []int{503, 503, 201}, 3, false},
		{"duplicate is success", []int{409}, 1, false},
		{"4xx is dropped", []int{422}, 1, true},
		{"gives up", []int{500, 500, 500, 500}, 4, true},
	} {
		var n atomic.Int32
		srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) {
			w.WriteHeader(tc.codes[min(int(n.Add(1))-1, len(tc.codes)-1)])
		}))
		a := newAPI(srv.URL, "tok")
		a.backoff = time.Millisecond
		err := a.Post(context.Background(), &Result{RunID: "r1"})
		srv.Close()
		if (err != nil) != tc.fails || int(n.Load()) != tc.calls {
			t.Errorf("%s: err=%v calls=%d", tc.name, err, n.Load())
		}
	}
}

// Fake Laravel serves one job, then nothing; the probe must ask for <= workers and post an "up".
func TestRunEndToEnd(t *testing.T) {
	target := status(204)
	defer target.Close()
	var mu sync.Mutex
	var maxAsked []string
	served := false
	posted := make(chan Result, 1)
	laravel := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		switch r.URL.Path {
		case "/probes/jobs":
			mu.Lock()
			defer mu.Unlock()
			maxAsked = append(maxAsked, r.URL.Query().Get("max"))
			if served {
				w.Write([]byte(`{"data":[]}`))
				return
			}
			served = true
			json.NewEncoder(w).Encode(map[string]any{"data": []Job{{RunID: "r1", Attempt: 1, URL: target.URL, LeaseExpiresAt: time.Now().Add(time.Minute)}}})
		case "/probes/results":
			var res Result
			json.NewDecoder(r.Body).Decode(&res)
			posted <- res
		}
	}))
	defer laravel.Close()

	ctx, cancel := context.WithCancel(context.Background())
	done := make(chan struct{})
	go func() { run(ctx, newAPI(laravel.URL, "tok"), newChecker(allowAll), 2); close(done) }()
	select {
	case res := <-posted:
		if res.RunID != "r1" || res.Outcome != "up" || res.StatusCode != 204 {
			t.Fatalf("bad result %+v", res)
		}
	case <-time.After(5 * time.Second):
		t.Fatal("no result posted")
	}
	cancel()
	<-done
	mu.Lock()
	defer mu.Unlock()
	if maxAsked[0] != "2" {
		t.Fatalf("first lease asked max=%s, want 2", maxAsked[0])
	}
}
