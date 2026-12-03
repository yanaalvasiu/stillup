# End-to-end run

Walks the whole chain by hand: setup, monitor, probe, incident, public page, subscriber email. Run it against a Compose stack (`docker compose up -d --build`, then `php artisan migrate`), or natively with the same pieces: Postgres, Redis, the API, `queue:work`, `schedule:work` and the probe.

1. **Services up.** `GET /api/v1/health/ready` is ok. The stack needs a queue worker (Compose has a `worker` service) or no mail is sent.
2. **Probe token.** `php artisan probes:create local`, put it in `PROBE_TOKEN`, start the probe. The probe refuses loopback and private targets, so test against a public URL you control (or a throwaway probe build that allows loopback; never change the production guard).
3. **Setup.** `POST /sanctum/csrf-cookie`, then `POST /api/v1/setup` with an `Origin` header matching `SANCTUM_STATEFUL_DOMAINS`. The CSRF token changes after setup; read the cookie again.
4. **Monitor.** `POST /api/v1/workspaces/{id}/monitors` with `published: true` and `interval_seconds: 30`. Checks appear under `/checks` within one interval.
5. **Subscriber.** `POST /api/v1/status/{id}/subscribers`, take the link from the confirmation mail (`MAIL_MAILER=log` writes it to the log), `POST /api/v1/status-subscriptions/confirm`.
6. **Outage.** Make the target return 500. After the failure threshold (3 checks) an incident opens, the public page shows `down`, the Atom feed lists it and a confirmed subscriber gets "Outage: ...".
7. **Recovery.** After 2 good checks the incident resolves and subscribers get "Resolved: ...". Unsubscribe with the link in the mail; a second use answers 422.
