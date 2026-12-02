// Command probe leases checks from the stillup API, runs them through an SSRF-safe
// HTTP client and posts the results. It never touches the database or Redis.
package main

import (
	"context"
	"log/slog"
	"os"
	"os/signal"
	"strconv"
	"sync"
	"syscall"
	"time"
)

func main() {
	base, token, workers := os.Getenv("PROBE_API_URL"), os.Getenv("PROBE_TOKEN"), 20
	if v := os.Getenv("PROBE_WORKERS"); v != "" {
		n, err := strconv.Atoi(v)
		if err != nil || n < 1 {
			slog.Error("PROBE_WORKERS must be a positive integer")
			os.Exit(1)
		}
		workers = n
	}
	if base == "" || token == "" {
		slog.Error("PROBE_API_URL and PROBE_TOKEN are required")
		os.Exit(1)
	}
	ctx, stop := signal.NotifyContext(context.Background(), os.Interrupt, syscall.SIGTERM)
	defer stop()
	run(ctx, newAPI(base, token), newChecker(public), workers)
}

// run leases only as many jobs as there are free workers, so no leased job waits for a slot.
func run(ctx context.Context, api *API, chk *Checker, workers int) {
	sem := make(chan struct{}, workers)
	var wg sync.WaitGroup
	defer wg.Wait()
	for ctx.Err() == nil {
		free := cap(sem) - len(sem) // only this goroutine adds, so this can only grow
		if free == 0 {
			pause(ctx, 100*time.Millisecond)
			continue
		}
		t0 := time.Now()
		jobs, err := api.Lease(ctx, min(free, 100)) // 100 is the API's max
		if err != nil {
			if ctx.Err() == nil {
				slog.Error("lease failed", "err", err)
				pause(ctx, 5*time.Second)
			}
			continue
		}
		if len(jobs) == 0 {
			pause(ctx, time.Second-time.Since(t0)) // guard against a server that does not long-poll
		}
		for _, j := range jobs[:min(len(jobs), free)] {
			sem <- struct{}{}
			wg.Add(1)
			go func() {
				defer wg.Done()
				defer func() { <-sem }()
				execute(ctx, api, chk, j)
			}()
		}
	}
}

func execute(ctx context.Context, api *API, chk *Checker, j Job) {
	res := chk.Run(ctx, j)
	// Nothing is posted on shutdown: the lease expires and Laravel reconciles the run to unknown.
	// Expired results are rejected by Laravel, not judged here, so probe clock drift cannot drop them.
	if res == nil {
		return
	}
	if err := api.Post(ctx, res); err != nil {
		slog.Error("post failed", "run_id", j.RunID, "err", err)
	}
}

func pause(ctx context.Context, d time.Duration) {
	select {
	case <-ctx.Done():
	case <-time.After(d):
	}
}
