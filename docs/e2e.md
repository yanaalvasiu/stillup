# End-to-end run

**Automated:** `scripts/smoke.sh` runs steps 3 to 7 below against a running stack and plays the probe itself, so it needs no public target. CI runs it on the Compose stack.

```bash
BASE=http://localhost:8080 ./scripts/smoke.sh   # about 3 minutes: 3 failing and 2 passing checks at 30s
```

Set `APP_URL` to the address users type, port included (it is also the link base in emails, `FRONTEND_URL` overrides it). With `MAIL_MAILER=log` the mail is in the **worker** container's log: `docker compose exec worker cat storage/logs/laravel.log`. Without the worker no mail is sent. The script checks that `unknown` results change no state and open no incident.

Walks the whole chain by hand: setup, monitor, probe, incident, public page, subscriber email. Run it against a Compose stack (`docker compose up -d --build`, then `php artisan migrate`), or natively with the same pieces: Postgres, Redis, the API, `queue:work`, `schedule:work` and the probe.

1. **Services up.** `GET /api/v1/health/ready` is ok. The stack needs a queue worker (Compose has a `worker` service) or no mail is sent.
2. **Probe token.** `php artisan probes:create local`, put it in `PROBE_TOKEN`, start the probe. The probe refuses loopback and private targets, so test against a public URL you control (or a throwaway probe build that allows loopback; never change the production guard).
3. **Setup.** `GET /sanctum/csrf-cookie`, then `POST /api/v1/setup` with an `Origin` header matching `SANCTUM_STATEFUL_DOMAINS`. The CSRF token changes after setup; read the cookie again.
4. **Monitor.** `POST /api/v1/workspaces/{id}/monitors` with `published: true` and `interval_seconds: 30`. Checks appear under `/checks` within one interval.
5. **Subscriber.** `POST /api/v1/status/{id}/subscribers`, take the link from the confirmation mail (`MAIL_MAILER=log` writes it to the log), `POST /api/v1/status-subscriptions/confirm`.
6. **Outage.** Make the target return 500. After the failure threshold (3 checks) an incident opens, the public page shows `down`, the Atom feed lists it and a confirmed subscriber gets "Outage: ...".
7. **Recovery.** After 2 good checks the incident resolves and subscribers get "Resolved: ...". Unsubscribe with the link in the mail; a second use answers 422.
