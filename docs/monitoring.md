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

Results are applied in the order of the run's scheduled slot, which the server owns. A result for an older slot than the newest one applied is stored but does not change state. Probe clocks are clamped between the run's slot and now. Results for a run created under an older monitor `revision` are stored but ignored. Evaluation happens in the same transaction that records the result, with the monitor row locked.

Confirmation checks are `purpose = retry` runs. They count toward consecutive failures but are not availability samples.

## Availability

`uptime = (known time - downtime) / known time`.

- Each up/down observation covers the time until the next one, at most twice the interval. All other time is unknown.
- Downtime is time spent in `down`, taken from state events, so it starts at the first failure.
- No known time gives N/A (`null`), never 100%.
- Paused time is excluded from both the window and known time, so it does not count as unknown. Maintenance windows do not exist yet.
- Rollups, retention and server-clamped times are not implemented yet.
