# Open-source uptime monitoring platform — implementation plan

Research date: 2026-12-02 | Status: Proposed, not implemented | Working name: TBD

## 1. Product vision
Build a polished, self-hostable alternative to commercial uptime monitoring services. A developer should be able to install it with Docker Compose, add a URL in under a minute, receive reliable outage alerts, and publish a branded status page. All self-hosted features are available without artificial plan limits; practical resource quotas remain configurable. Optional hosted service can fund maintenance. Build independently; do not copy proprietary code, artwork or branding.

## 2. Competitor research
| Reference | Observed behavior | Design takeaway |
|---|---|---|
| [Uptime Kuma repository](https://github.com/louislam/uptime-kuma) | Self-hosted, many check protocols, 20-second intervals, many alert integrations, multiple status pages, MIT license | Simple installation and broad integrations matter |
| [Better Stack regions](https://betterstack.com/docs/uptime/locations-and-regions/) | Default checks from at least four locations; incident requires failures from at least three | Confirm outages independently |
| [Better Stack incidents](https://betterstack.com/docs/uptime/working-with-incidents/) | Incident acknowledgment and resolution workflow | Separate check results from actionable incidents |
| [Better Stack status updates](https://betterstack.com/docs/uptime/creating-status-report-and-status-update/) | Automatic and manual public incident reports | Separate internal diagnosis from public communication |
| [Better Stack monitor API](https://betterstack.com/docs/uptime/api/list-all-existing-monitors/) | Configurable status codes, headers, redirects, TLS and network options | Provide sensible defaults and advanced settings |
| [UptimeRobot intervals](https://help.uptimerobot.com/en/articles/11360876-what-is-a-monitoring-interval-in-uptimerobot) | Plan-dependent intervals and reduced recheck frequency during extended outages | Consider optional outage backoff with transparent recovery latency |
| [OpenStatus repository](https://github.com/openstatusHQ/openstatus) | Distributed regions, private agents, YAML/Terraform, CLI, incident management, AGPL-3.0 | Treat probes and configuration automation as first-class features |

Research is based on public documentation and repository descriptions, not hands-on benchmarks or a full source-code audit. Competitor internal architectures are not inferred as fact. The implementation below is an original proposal.

## 3. Technology and architecture
- React + Vite + TypeScript + Tailwind CSS; accessible component primitives and Recharts.
- Laravel API, authentication via Sanctum (same-origin reverse proxy), PostgreSQL, Redis, Horizon workers, Laravel Scheduler.
- Docker Compose with web, API, scheduler, monitoring worker, notification worker, PostgreSQL, Redis and HTTPS reverse proxy. Use immutable versioned images, persistent volumes, health checks and restart policies.
- Use a Go probe engine from MVP, running locally as a separate container; remote deployment of the same binary follows in v2. Laravel owns scheduling, authorization, persistence, incident evaluation and notifications. Go owns bounded network execution and timings.
- Contabo or any Linux VPS; external SMTP and domain optional. No paid monitoring API required.
- Start modular monolith rather than microservices. Separate workers from interactive API; support independently deployed public status snapshots later.

```mermaid
flowchart TD
  UI[React + Vite dashboard] --> API[Laravel API]
  API --> DB[(PostgreSQL)]
  S[Scheduler] --> Q[Redis check queue]
  Q --> D[Laravel dispatch API]
  D --> W[Local Go probe]
  W --> T[Target services]
  W --> R[Result ingestion]
  D --> P[Remote Go probes v2]
  P --> T
  P --> R
  R --> DB
  R --> E[Incident evaluator]
  E --> DB
  E --> O[Transactional outbox]
  O --> N[Notification workers]
  O --> SP[Public status snapshots]
  N --> C[Email / Telegram / Discord / Webhooks]
```

### Architecture decision record — revised

| Choice | Alternatives and trade-offs | Decision |
|---|---|---|
| React + Vite | Next.js offers SSR and integrated routing; adds runtime complexity when Laravel already owns the API | Static dashboard build; Laravel serves or pre-renders public status pages for SEO and resilience |
| PostgreSQL | MySQL also supports partitioning, indexes and high write throughput; neither is universally faster | Native PostgreSQL for flexible indexes (including partial indexes), range partitioning, analytical SQL and transactional constraints |
| Go probes | PHP async HTTP can be sufficient and reduces language count; Go adds a second toolchain but offers a compact deployable agent and bounded concurrency | Go from MVP; benchmark against PHP if the extra complexity is not justified |
| Native PostgreSQL | TimescaleDB can simplify time-series retention and aggregation but adds extension and deployment constraints | No required extension initially; revisit using measured data and license review |
| Redis | PostgreSQL-backed queues reduce service count; Kafka adds operational overhead | Redis for Laravel queues and cache; durable outbox in PostgreSQL remains authoritative |
| Docker Compose | Kubernetes adds orchestration and operational overhead | Compose first; no Kubernetes requirement |

These are engineering judgments, not measured performance rankings. Familiarity is a maintenance consideration, not evidence of throughput. Use supported stable versions and pin tested container tags. Avoid adding a service solely because competitors use it.

### Probe contract and execution boundary
Laravel dispatches jobs through a versioned authenticated internal HTTPS API. The Go probe long-polls for bounded batches of leased jobs and posts idempotent results with run ID, attempt, probe ID, observed timestamps and classified timings. Do not consume Laravel serialized Horizon jobs directly from Go or give remote probes database/Redis credentials. Use scoped rotating agent credentials, lease expiration, bounded retry and reconciliation. Keep raw credentials out of logs; deliver only necessary per-job secrets. The local probe uses the same contract as remote probes. Go must enforce SSRF controls at DNS resolution, connection and every redirect, including IPv6 and DNS rebinding protections; apply network egress isolation independently. Laravel validates ingestion and owns state transitions. Use bounded goroutine pools, per-target limits, cancellation, reusable HTTP transports where security permits, and capped response reads. Horizon handles PHP jobs only. A probe failure is unknown, not target downtime.

### Performance decision gates
Benchmark the selected stack with controlled targets and identical request schedules. Compare Go versus PHP async execution on CPU, RSS, throughput, p95 scheduling delay, timeout behavior and correctness. Compare PostgreSQL versus MySQL only if database choice remains in question, using equivalent indexes, durability, retention and data distributions; measure ingest throughput, p95 dashboard queries, storage including indexes, retention cleanup and backup/restore. Start with native PostgreSQL and batch ingestion; consider TimescaleDB or other storage only after profiling demonstrates a bottleneck. No capacity or speed advantage is guaranteed before testing.

## 4. Feature scope and priorities
| Feature | Release |
|---|---|
| HTTP/HTTPS, response times, custom intervals, incident history | MVP |
| Email, Telegram, Discord and signed webhooks | MVP |
| Public status pages, custom domains, manual incidents | MVP |
| Ownership, workspaces, basic RBAC, API keys | MVP |
| SSL expiry, keyword and JSON assertions, API requests | v1 |
| DNS, TCP, ICMP, heartbeat/cron, domain expiry | v1 |
| Maintenance windows, subscriber alerts, export, audit log | v1 |
| Multi-region probes, quorum decisions, private agents | v2 |
| Escalation policies, Slack, browser transactions, content changes | v2+ |
| CLI, YAML import/export, Terraform provider | v2+ |

## 5. Monitoring engine specification
### HTTP configuration
Name, URL, method (GET/HEAD initially; safe opt-in POST later), interval (default 60s; 30/60/300s presets), timeout (default 10s), expected status range (default 200–299), redirect policy (max 5), TLS validation on, optional encrypted credentials/headers, keyword/JSON assertion, latency threshold, tags, assigned probe regions, alert policy and enabled flag. First check is queued on creation. Show a preview result before saving where possible; apply identical security controls.

### Scheduling and execution
- Scheduler wakes once per second or uses a persistent dispatcher; select due enabled monitors using indexed `next_check_at`, claim with row locks / SKIP LOCKED and atomically insert a check-run/outbox job. Do not rely on a cron entry per monitor. Add bounded jitter and fair per-workspace concurrency.
- Use UTC timestamps and fixed cadence; skip missed slots instead of producing a burst after restart. Use unique `(monitor_id, scheduled_at, probe_id, attempt)` identifiers and idempotent ingestion. Jobs have bounded deadlines, leases, retry policies and dead-letter handling. A reconciliation task repairs abandoned dispatches.
- Resolve and validate destination, establish connection, perform bounded request, classify result, persist timestamps and timings; record DNS/connect/TLS/TTFB/total where measurable. Do not fabricate missing timings. Cap decompressed response bytes and never persist full bodies by default.
- Distinguish target failures (timeout, DNS, TLS, unexpected status, assertion failure) from monitoring failures (queue delay, probe outage, expired job). Monitoring failures are unknown, not downtime.
- Run check workers concurrently with global, per-tenant and per-target limits. Use separate queues for check, notification, aggregation and housekeeping workloads.

### Incident state machine
Monitor states: pending, up, suspect, degraded, down, recovering, paused, unknown. Maintenance is a separate overlay. Incident states: open, acknowledged, resolved. Store immutable events and current state separately.

Single-region defaults: first failed check makes monitor suspect; perform two confirmation attempts approximately 10 and 20 seconds after first failure (subject to timeouts and no overlapping requests); three consecutive target failures open an incident, backdated to first failure. A passing confirmation clears suspicion. Two consecutive successes resolve an incident, with recovery effective from first success. Thresholds configurable. Retry observations do not count as extra scheduled availability samples. Latency degradation uses a configurable consecutive breach threshold, separate from outage detection. Late results cannot overwrite newer state; serialize transitions per monitor and enforce one open incident per monitor and condition.

Multi-region v2: use 3 independent probes by default, require at least 2 target failures in the same check window and confirm on a second round before global outage. Regional failure without quorum is localized degradation; missing probes reduce confidence, not availability. Require configured quorum of healthy results for recovery. Display probe health, regional breakdown and quorum policy. These defaults are proposed, not competitor algorithms. Monitor probe heartbeats, queue lag and clock skew. Never silently treat missing regions as healthy.

### Additional checks
- TLS: inspect certificate expiry and verification; deduplicate 30/14/7/1-day warnings; support SNI.
- Domain expiry: RDAP where supported, rate limit/cache daily lookups; show unknown if data unavailable (not all TLDs expose expiry).
- TCP: connect with timeout; restricted ports and destination security. DNS: validate record type/value via approved resolvers. ICMP: isolated worker with minimal capability, no root.
- Heartbeat: unique secret token, expected arrival interval and grace period; hash stored token, rate limit, rotate; alert when missing.
- API: custom headers/auth, bounded JSON path assertions and read-only defaults. Warn clearly for requests with side effects.
- Content changes: opt-in normalized hash or selector, debounce and redact; separate from uptime.
- Browser transactions: isolated Playwright container with network policy, memory/time limits and no host access, screenshots opt-in and redacted.

## 6. Availability and performance metrics
Define uptime as `(known eligible time - confirmed downtime) / known eligible time * 100`. Derive from state transitions and bounded observation coverage; gap longer than twice interval (configurable) becomes unknown until observation resumes. Exclude paused and maintenance periods from SLA denominator by default and show exclusions. Publish downtime, unknown duration and coverage percentage separately; no known time = N/A. Do not count unmonitored days as 100%. Show degraded time separately. Acknowledge sampling uncertainty; timestamps are observations, not exact physical outage boundaries.

Store raw checks for 30 days by default, hourly aggregates for 90 days and daily aggregates for 365 days; configurable and documented. Aggregate counts, sums, min/max and mergeable latency histogram buckets for approximate p50/p95/p99 (do not average percentiles). State intervals supply downtime totals; bucket split across UTC boundaries; charts localize presentation. Recompute affected buckets for accepted late events. Use native PostgreSQL range partitioning by scheduled timestamp when benchmarks justify it; partitioned unique constraints must include the partition key. Consider BRIN for large append-oriented time ranges and B-tree indexes for monitor/time lookups. Partition high-volume tables monthly when necessary; do not delete data before aggregation succeeds.

Workload: 100 monitors at 60s = 144,000 scheduled checks/day, 4.32M/month or ~0.864 GB raw at assumed 200 bytes/check excluding indexes/WAL/retries. 1,000 monitors = 43.2M/month; three regions triple baseline. Average QPS = monitors × regions / interval. Required concurrency approximately QPS × mean duration, plus peak and timeout headroom. Start testing on 2–4 GB RAM VPS; actual capacity must be benchmarked. A single VPS is a failure domain, not high availability.

## 7. Database design
Use UUID/ULID primary keys, UTC timestamps, foreign keys, workspace ownership, indexes and migrations. Avoid exposing internal identifiers or secrets publicly.

| Table | Key fields / purpose |
|---|---|
| users, workspaces, workspace_members | identity, roles, invitations, membership uniqueness |
| monitors | workspace_id, type, config, interval, next_check_at, enabled, current_state, revision |
| monitor_secrets | encrypted request credentials, key version |
| probes | name, region, workspace scope, token hash, last_seen, capabilities |
| monitor_probes | monitor/probe assignments |
| check_runs | monitor, scheduled_at, revision, deadline, dispatch state |
| monitor_checks | run/probe/attempt unique key, result, status_code, timings, error class, observed_at |
| monitor_state_events | old/new state, effective_at, reason, run_id |
| incidents | monitor, condition, status, started_at, acknowledged_at/by, resolved_at, severity |
| incident_events | actor, transition, comment, timestamp |
| notification_channels | workspace, type, encrypted configuration, enabled |
| monitor_notification_channels | assigned channels and policy |
| outbox_events / notification_deliveries | event, idempotency key, attempts, next_retry, status |
| status_pages | workspace, slug, domain, theme, visibility, publish flags |
| status_page_groups / status_page_components | order, public labels, linked monitor or manual state |
| status_reports / status_report_updates | public message, impact, lifecycle, affected components |
| subscribers | verified address, scope, unsubscribe token hash |
| maintenance_windows | start/end, recurrence, timezone, targets |
| monitor_rollups_hourly / daily | time buckets, durations, counters, latency histogram |
| api_tokens / audit_logs | scoped hashed keys; redacted actor/action metadata |

Index monitors(enabled,next_check_at), checks(monitor_id, observed_at), incidents(workspace/monitor, started_at), deliveries(status,next_retry), state events(monitor_id,effective_at). Partial unique open-incident constraint. Enforce tenant boundaries at query and authorization layers. Public endpoints use explicit projection DTOs.

## 8. API design
Versioned REST `/api/v1`; JSON, validation errors, cursor pagination, bounded date ranges; OpenAPI spec. Cookie auth + CSRF for dashboard, scoped hashed tokens for automation. Rate limit by identity/workspace/IP.

| Endpoint | Responsibility |
|---|---|
| GET/POST /monitors | list/create |
| GET/PATCH/DELETE /monitors/{id} | detail/config/delete |
| POST /monitors/{id}/check | rate-limited immediate check |
| POST /monitors/{id}/pause or /resume | scheduling control |
| GET /monitors/{id}/checks or /metrics | history and aggregates |
| GET /incidents | filters/cursor |
| POST /incidents/{id}/acknowledge or /resolve | incident workflow; resolution does not falsify current monitored state |
| POST/GET /notification-channels | create/list; PATCH/DELETE item; POST item/test |
| POST/GET /status-pages | create/list; PATCH item; publish/unpublish actions |
| POST /status-pages/{id}/reports | publish public incident; POST report/updates |
| GET /public/status/{slug} | sanitized cached public status |
| POST /heartbeats/{token} | heartbeat arrival, no token logs |
| POST /probes/heartbeat, /probes/results | authenticated probe ingestion |
| GET /probes/jobs | leased, scoped polling with backpressure |
| GET /health/live, /health/ready | process and dependency readiness, no secret exposure |

Dashboard updates via polling initially (15–30s), SSE or WebSockets later; authorize private streams and reconnect with resync.

## 9. UI/UX specification
Minimal developer-focused UI, restrained grayscale, green/red/amber only for semantic status, subtle borders, consistent spacing and typography, responsive desktop/mobile, keyboard navigation and WCAG AA contrast. Do not use color alone. No gratuitous gradients or oversized statistic cards.

- Onboarding: initial administrator setup, timezone, add first monitor with URL and name, optional alerts, first result and next steps. Disable public signup by default in self-hosted installations.
- Overview: counts (up/down/degraded/unknown), active incidents, searchable monitor list, tags/filters, latency, last check, compact 30/90-day uptime bars. Empty/loading/error/stale states.
- Monitor detail: status, 24h/7d/30d response chart, regional performance, availability and coverage, recent checks, event/incident timeline, certificate data and settings. Tooltips show exact bucket date and unknown intervals. Actions: pause, run check, duplicate, edit, archive.
- Monitor create/edit: simple fields first, advanced options collapsed, masked secrets, validation and test request.
- Incidents: active/resolved filters, duration, root symptom, affected service, acknowledgment and timeline, public update action.
- Status pages: editor, component reorder/group, preview, themes, domain verification, publish switch, subscription settings, maintenance schedule.
- Notifications: channel list, setup instructions, test delivery, delivery history, quiet hours and escalation settings as supported.
- Settings: workspace, members, roles, tokens, retention, probe management, audit and system health.
- Public page: company logo/name, overall state, freshness indicator, components and 90-day history, incident updates, scheduled maintenance, subscribe and RSS. Show no private targets, credentials, internal logs or raw errors.

## 10. Notifications and public communications
Send on confirmed outage, recovery, configurable degraded state, certificate/domain expiry and heartbeat loss. Each includes public-safe service name, timestamps, duration, error class, dashboard link and region summary. Telegram bot token/chat ID, Discord webhook, SMTP, generic signed webhook; Slack later. Encrypt secrets; redact URLs and tokens. Test channel before activation. Transactional outbox plus deduplication keys per incident/event/channel; exponential retry with jitter, respect Retry-After, cap retries, dead-letter and visible delivery logs. At-least-once delivery; external providers can duplicate after ambiguous timeouts. Never resend a new outage notification each check. Optional reminder/escalation policies and suppression during maintenance; surface suppression reasons. Recovery alerts pair with notified outages.

Public status reports may be automatic or manual; keep internal incidents separate. Support investigating, identified, monitoring, resolved public updates, component impacts and scheduled maintenance. Verify custom domain control via DNS before routing; automate TLS with reverse proxy. Cache public snapshots with bounded freshness and purge on updates. Later deploy snapshots to independent object storage/CDN so main server outage does not take status page down; show stale/last updated if pipeline fails. Email subscriptions require double opt-in and unsubscribe; rate-limit and prevent enumeration.

## 11. Security, privacy and abuse prevention (release blockers)
- SSRF: only approved schemes per check type, canonical URL parsing, reject userinfo/ambiguous encodings, resolve all A/AAAA records, reject loopback, private, link-local, reserved/special-use, multicast, IPv4-mapped private addresses and cloud metadata destinations. Pin validated IP at connection while retaining Host/SNI; revalidate every redirect and DNS resolution; no proxy environment bypass. Enforce egress firewall as defense in depth. Apply controls to webhook tests, custom domain checks, browser and every outbound request. Test DNS rebinding, redirects and IPv6 bypasses.
- Public/hosted deployments must prevent scanning/abuse: verified ownership for high-frequency, nonstandard-port or potentially mutating checks; safe port allowlist, per-domain/workspace limits, abuse reporting and disablement. Private-network monitoring only via explicit trusted private agent configuration, isolated from management services; never default globally.
- RBAC: owner/admin/editor/viewer; check workspace on every endpoint, job and event. Invitation expiry, session rotation, strong password hashing, CSRF, secure cookies, 2FA before broad public launch. API tokens scoped, revocable and hashed.
- Encrypt secrets at rest; TLS in transit; never commit .env; redact logs and public output. Probe credentials scoped, rotatable, authenticated via TLS; signed job identity/revision, reject replay and expired results.
- Bound request size, decompressed response size, execution time, concurrency and redirects. Disable unsafe parser features. Validate inputs, escape output and set CSP; restrict webhook destinations. Run containers non-root with minimal privileges; no Docker socket access by default.
- Dependency scanning, secret scanning, pinned builds, security contact and disclosure policy. Minimize collected data and support deletion/export. Avoid storing arbitrary monitored response content.

## 12. Repository organization
```text
apps/web/                 # React + Vite UI and status pages
apps/api/                 # Laravel API, scheduler, jobs, domain services
apps/api/app/Monitoring/  # dispatch, ingestion, scheduler, evaluator
apps/api/app/Incidents/
apps/api/app/Notifications/
apps/api/app/StatusPages/
apps/probe/               # Go probe engine (local MVP, remote v2)
packages/contracts/       # OpenAPI and generated types
infra/                    # Compose, proxy, container builds
examples/                 # sample configs and demo fixtures
scripts/                  # install, backup, restore, smoke tests
docs/                     # architecture, install, security, API, contributing
.github/workflows/        # CI, releases, scans
compose.yaml
.env.example
README.md
LICENSE
SECURITY.md
CONTRIBUTING.md
plan.md
```

## 13. Deployment and operations
Local development: Docker Compose, `.env.example`, generated APP_KEY and database secrets, migrations, seeded fake data. Production: build/pull signed versioned containers, configure domain/HTTPS, run migrations once with lock, start services, complete admin setup, verify health and sample alert. Target simple install command `docker compose up -d` after configuration; document prerequisites and exact tested steps. Expose only proxy ports; PostgreSQL and Redis private. Persistent DB volumes; separate worker process health, queue lag, scheduled-vs-completed counts, probe last_seen, notification failures, DB disk usage. Structured redacted logs with correlation identifiers. External independent uptime check of monitoring installation.

Daily encrypted PostgreSQL dumps to off-site S3-compatible storage such as R2; retain 7 daily/4 weekly/3 monthly by default. Back up configuration and encryption keys separately, securely. Redis queues are recoverable via outbox/reconciliation. Test restoration on fresh instance and record RPO/RTO; initial targets RPO 24h/RTO 2h, not guaranteed. Document upgrades, compatible schema rollback strategy, backup before migrations, release notes and disaster recovery. Single VPS start; scale workers horizontally, partition/aggregate DB, separate database, add independent probes and status CDN as demand grows.

## 14. Testing and acceptance criteria
- Unit: URL validation, status classifier, state machine, retry deadlines, maintenance, uptime math, rollups, permissions.
- Integration: controlled target servers for 200/503, slow, timeout, redirects, DNS errors, TLS errors, malformed response; Redis/PostgreSQL scheduling, idempotency, notification outbox and retries.
- Security: SSRF bypass suite, cross-tenant IDOR, CSRF, XSS, rate limits, probe replay, secret leakage and custom-domain takeover prevention.
- E2E: setup → create monitor → passing checks → confirmed outage → one logical alert → acknowledgment → recovery → status page update. Verify pause/resume, maintenance and external provider failure. Accessibility and mobile checks.
- Failure tests: kill worker mid-check, duplicate deliveries, restart scheduler, unavailable Redis/DB, delayed/reordered probe results, probe outage. Unknown must not falsely display up or trigger target outage.
- Load target: 100 monitors at 60s on proposed small VPS; run for 24h with mixed latency/timeouts. Measure p95 scheduling lag under 5s under baseline workload, no lost logical runs, stable memory and bounded queues; tune before declaring capacity. Test 1000 monitors as stretch goal. Confirm status page never exposes private fields.
- Release gate: successful clean installation and upgrade, backup restore, test suite, no known critical vulnerabilities, public documentation and sample live demo with synthetic targets.

## 15. Roadmap (incremental, estimates not commitments)
### Phase A — Foundation (week 1)
- [ ] Repo, CI, Compose and local dev environment
- [ ] Auth, workspaces, roles, database migrations, OpenAPI starter
- [ ] UI shell and setup wizard
### Phase B — Core engine (weeks 2–3)
- [ ] Go probe with secure HTTP transport, Laravel scheduler, dispatch API, queues, check persistence
- [ ] State machine, incident lifecycle, idempotency and coverage metrics
- [ ] Monitor CRUD, dashboard and charts
- [ ] SSRF/security unit and integration tests
### Phase C — MVP experience (weeks 4–5)
- [ ] Email, Telegram, Discord and webhook delivery
- [ ] Public status pages, groups, reports, custom domain verification and TLS
- [ ] Incident UI, pause/resume, retention and system health
- [ ] Installation, backup/restore, load tests, accessibility and security review
- [ ] Publish MVP with single-region limitation clearly stated
### Phase D — v1 (weeks 6–8+)
- [ ] TLS/domain expiry, keyword/JSON/API, TCP/DNS/ICMP and heartbeat checks
- [ ] Maintenance, subscriber email/RSS, export, audit and 2FA
- [ ] Expanded notification integrations; public-hosting abuse guardrails
### Phase E — v2 (subsequent releases)
- [ ] Remote agents, multi-region quorum, private networks, probe health
- [ ] Independent public status hosting, escalation, on-call integrations
- [ ] CLI/YAML/Terraform, browser transactions and content change detection

## 16. Open-source adoption and monetization
Choose AGPL-3.0 provisionally to require network users of modified covered software to be offered corresponding source; MIT if permissive adoption is preferred. Final license requires owner decision and dependency review. No proprietary feature gating in self-hosted edition. Offer paid managed hosting for convenience, limits based on real infrastructure costs, optional support; do not promise free unlimited hosted monitoring. Build original visual identity and README with screenshots, 60-second demo video, quickstart, architecture, security guidance and comparison based on verified facts. Publish Docker images, tagged semantic versions, changelog, issue templates, contributing guide, good-first-issue tasks and public roadmap. Share on GitHub, self-hosting communities and developer forums without spam. Demo uses owned/synthetic targets and bounded permissions. Measure activation, install success, alert reliability and community engagement; telemetry opt-in only.

## 17. Decisions and unresolved questions
- Name/branding, final license, hosting regions and budget are not yet selected.
- Laravel/React + Vite stack, PostgreSQL/Redis, 60s interval, 3-failure/2-success thresholds, retention and phased delivery are design defaults, not user-confirmed requirements.
- Deployment assumes initially trusted self-hosted administrators; public multi-tenant hosting requires additional hardening and abuse controls before launch.
- Revision: React + Vite, Laravel, native PostgreSQL, Redis and Go probes are selected provisionally; the comparative rationale and validation gates are in section 3. No implementation or benchmark has been performed. Capacity, timeline, costs and recovery objectives must be validated. Distributed monitoring and independent status hosting are later milestones, not MVP claims.
- Before implementation: confirm license, decide whether the MVP must be distributed, establish target hosting budget and choose initial retention. Keep architecture modular and avoid unnecessary services.
