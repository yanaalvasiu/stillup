# probe

Go engine that leases checks from the API, runs them, and posts results. It holds no database or Redis credentials. Stdlib only.

| Env | Meaning |
|---|---|
| `PROBE_API_URL` | API base, e.g. `http://api/api/v1` (required) |
| `PROBE_TOKEN` | probe bearer token (required, never logged) |
| `PROBE_WORKERS` | concurrent checks, default 20 |

Contract: `GET /probes/jobs` and `POST /probes/results` in `packages/contracts/openapi.yaml`.

## Rules the code keeps

- Every connection's resolved `ip:port` is checked in the dialer, so DNS rebinding, redirects, IPv6 and IPv4-mapped addresses share one gate (`guard.go`). Loopback, private, link-local, metadata, CGNAT and special-use ranges are refused. No proxy, no keep-alive, max 5 redirects, no userinfo in URLs.
- A refused destination or bad job is `unknown` (`blocked`/`invalid`), never `down`.
- If the probe cannot finish a check (shutdown) it posts nothing; the lease expires and Laravel marks the run unknown.
- The API client never follows redirects, so the token stays on `PROBE_API_URL`.

## Not yet

Keyword/JSON assertions, POST checks, custom headers and credentials, per-target limits, a compose service (the Laravel endpoints are not built yet), and checking private targets (v2).

```bash
cd apps/probe && go vet ./... && go test -race ./...
```
