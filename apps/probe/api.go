package main

import (
	"bytes"
	"context"
	"encoding/json"
	"fmt"
	"io"
	"net/http"
	"strings"
	"time"
)

const leaseWait = 20 * time.Second // long-poll window asked of Laravel

// API talks to Laravel. It has no SSRF guard (Laravel is on the private network) but never
// follows redirects, so the bearer token cannot leave API_URL.
type API struct {
	base, token string
	hc          *http.Client
	backoff     time.Duration
}

func newAPI(base, token string) *API {
	return &API{
		base: strings.TrimRight(base, "/"), token: token, backoff: 500 * time.Millisecond,
		hc: &http.Client{Timeout: leaseWait + 15*time.Second, CheckRedirect: func(*http.Request, []*http.Request) error {
			return http.ErrUseLastResponse
		}},
	}
}

func (a *API) do(ctx context.Context, method, path string, body []byte) (*http.Response, error) {
	req, err := http.NewRequestWithContext(ctx, method, a.base+path, bytes.NewReader(body))
	if err != nil {
		return nil, err
	}
	req.Header.Set("Authorization", "Bearer "+a.token)
	req.Header.Set("Accept", "application/json")
	if body != nil {
		req.Header.Set("Content-Type", "application/json")
	}
	return a.hc.Do(req)
}

// Lease asks for at most max due jobs (long poll). An empty slice is normal.
func (a *API) Lease(ctx context.Context, max int) ([]Job, error) {
	resp, err := a.do(ctx, http.MethodGet, fmt.Sprintf("/probes/jobs?max=%d&wait=%d", max, int(leaseWait.Seconds())), nil)
	if err != nil {
		return nil, err
	}
	defer resp.Body.Close()
	if resp.StatusCode != http.StatusOK {
		return nil, fmt.Errorf("lease: status %d", resp.StatusCode)
	}
	var env struct {
		Data []Job `json:"data"`
	}
	err = json.NewDecoder(io.LimitReader(resp.Body, 1<<20)).Decode(&env)
	return env.Data, err
}

// Post delivers a result. Results are idempotent per (run_id, attempt), so 5xx, 429 and
// network errors are retried; 409 means already recorded; other 4xx are dropped.
func (a *API) Post(ctx context.Context, r *Result) error {
	b, _ := json.Marshal(r)
	for i := 0; ; i++ {
		code := 0
		resp, err := a.do(ctx, http.MethodPost, "/probes/results", b)
		if err == nil {
			code = resp.StatusCode
			resp.Body.Close()
		}
		switch {
		case code >= 200 && code < 300, code == http.StatusConflict:
			return nil
		case code >= 400 && code < 500 && code != http.StatusTooManyRequests:
			return fmt.Errorf("post result: status %d", code)
		case i == 3:
			return fmt.Errorf("post result: gave up (status %d)", code)
		}
		select {
		case <-ctx.Done():
			return ctx.Err()
		case <-time.After(a.backoff << i):
		}
	}
}
