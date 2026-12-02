# How monitoring decides up and down

A probe posts one `up`, `down` or `unknown` result per check. Only `up` and `down` move a monitor's state. `unknown` (probe could not run the check, blocked destination, expired run) is recorded but never counts as a failure or a success.

## States

`pending` (no observations yet), `up`, `suspect`, `down`, `recovering`, `paused`. `degraded` is a passing monitor that is too slow (below).

`unknown` is not stored. A monitor shows `unknown` when its last up/down observation is missing or older than twice its interval (`Monitor::effectiveState`).

| Event | Transition |
|---|---|
| first failure | `up` or `pending` to `suspect`; a confirmation check is queued 10 seconds later |
| success while suspect | back to `up`, no incident |
| 3 consecutive failures (`failure_threshold`) | `down`, incident opened, backdated to the first failure |
| first success while down | `recovering` |
| 2 consecutive successes (`recovery_threshold`) | `up`, incident resolved, effective from the first success |
| failure while recovering | back to `down`, same incident |

### Degraded

Set `latency_threshold_ms` (null, the default, turns it off). A passing check slower than that is a slow check. After `degraded_threshold` slow checks in a row (default 3) an `up` monitor becomes `degraded`; after `recovery_threshold` fast checks in a row it goes back to `up`. A failure moves it to `suspect` like any other. Degraded opens no incident and is not downtime. The two threshold fields do not start a new revision.

Only one unresolved (open or acknowledged) incident exists per monitor and condition; a database index enforces it.

## Incidents by hand

`GET /incidents` lists them, `POST /incidents/{id}/acknowledge` and `/resolve` change them (owner, admin or editor). A manual resolve changes only the incident: recorded downtime and availability stay as they were, and the monitor's state is not touched. If the monitor is still down, it stays down and no new incident opens until it recovers and fails again. Repeating a step, or acknowledging or resolving a resolved incident, is a 409.

## Pause, resume and edits

- Pausing sets state `paused`, drops queued checks and stops scheduling. Results that arrive later are stored but change nothing. Resuming schedules a check now, resets the counters, and goes to `down` if an incident is still unresolved, otherwise `pending`.
- Editing a monitor's url, method, timeout or status range starts a new `revision` and resets the counters (stored state is kept so an open incident can still recover). Name and interval edits do not.

## Ordering and safety

Each result also gets a server-clamped time (`clamped_at`): the probe's `observed_at` placed between the run's slot and the moment we stored it. Availability, rollups and state changes use it, never the raw `observed_at`.

Results are applied in the order of the run's scheduled slot, which the server owns. A result for an older slot than the newest one applied is stored but does not change state. Probe clocks are clamped between the run's slot and now. Results for a run created under an older monitor `revision` are stored but ignored. Evaluation happens in the same transaction that records the result, with the monitor row locked.

Confirmation checks are `purpose = retry` runs. They count toward consecutive failures but are not availability samples, and neither availability nor rollups count them.

## Availability

`uptime = (known time - downtime) / known time`.

- Each up/down observation covers the time until the next one, at most twice the interval. All other time is unknown.
- Downtime is time spent in `down`, taken from state events, so it starts at the first failure.
- No known time gives N/A (`null`), never 100%.
- Paused time and maintenance windows are excluded from the window, known time and downtime, so they do not count as unknown, and a monitor that is down during maintenance accrues no downtime. Overlapping exclusions are counted once.
- Maintenance windows (`/monitors/{monitor}/maintenance-windows`) are per monitor, at most 7 days long. They cannot start in the past and cannot be removed once started, because rollups are final once written. Incidents and the public status page are not changed by a window yet.

## Rollups and retention

`monitor_rollups` holds one row per monitor and UTC hour or day: `window_seconds` (the bucket minus paused time), `known_seconds`, `downtime_seconds`, check counts by outcome, and latency sum and max over `up` checks. They are seconds, not percentages, so buckets add up. `GET /monitors/{monitor}/rollups?period=hour|day&from&to` reads them (range-bounded: 744 hours or 366 days).

The scheduler runs `php artisan rollups:run` every 5 minutes in the background; run it by hand to backfill. Only complete hours and days are written. An hourly row is computed from the raw checks and state events; a daily row is the sum of its hourly rows, so it stays right after raw data is gone. Each run recomputes the last 3 hours, which is how late results (accepted for at most timeout + 15 seconds) and backdated state events (about 10 minutes with the default thresholds) are picked up. A bucket older than that is final; a monitor's interval change does not rewrite old rows.

| Data | Kept |
|---|---|
| Raw runs and checks | 30 days, and never before they are rolled up |
| Hourly rows | 90 days, and only once their day is summed |
| Daily rows | 2 years |
| State events and incidents | forever |

The values are constants on `App\Monitoring\Rollups`. `availability_24h` reads raw checks, so it only covers windows inside the raw retention.

## Status page

A monitor with `published: true` shows on `/status/{workspace id}`, fed by the public `GET /api/v1/status/{workspace}`. Each component is only its name, its current state (`ok`, `degraded`, `down`, `unknown`), uptime over the range and one status per bucket. `?range=24h|7d|30d|90d` (default `90d`) picks the window: hourly buckets for 24h and 7d, UTC days for 30d and 90d. Past buckets come from rollups, the current one from raw checks; a bucket with no known time is `unknown`, and uptime is `null` with no known time. The headline follows current states, so a blip earlier today does not keep it red. Unresolved down incidents of published monitors are listed too, as a title, `investigating` or `acknowledged`, and a start time. Outages resolved in the last 90 days follow as `history` (title, start, end; newest first, at most 20). Nothing else about a monitor is public.
