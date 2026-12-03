#!/usr/bin/env bash
# End-to-end smoke test against a running stack (Compose or native). It plays the probe itself,
# so no public target is needed: setup, publish a monitor, fail it, check the incident and the public page,
# recover it, check again, and confirm the mail was queued and sent.
#
#   BASE=http://localhost:8088 ./scripts/smoke.sh
#
# Needs: curl, jq. The stack needs the scheduler and the queue worker running.
# DC is the compose command (default `docker compose`). ARTISAN runs artisan inside the stack; MAIL_LOG prints the mail log (MAIL_MAILER=log).
set -euo pipefail

BASE=${BASE:-http://localhost:8088}
API=$BASE/api/v1
DC=${DC:-docker compose}
ARTISAN=${ARTISAN:-$DC exec -T api php artisan}
# Mail is sent by the worker, so that is the container whose log has it.
MAIL_LOG=${MAIL_LOG:-$DC exec -T worker cat storage/logs/laravel.log}
HOST=${BASE#*://}
JAR=$(mktemp)
SUFFIX=$(date +%s)
EMAIL="smoke-$SUFFIX@example.test"
trap 'rm -f "$JAR"' EXIT

step() { printf '\n== %s\n' "$*"; }
fail() { printf 'FAIL: %s\n' "$*" >&2; exit 1; }
req() { # method path [json]
  local xsrf; xsrf=$(awk '$6=="XSRF-TOKEN"{print $7}' "$JAR" | tail -1 | sed 's/%3D/=/g')
  curl -fsS -b "$JAR" -c "$JAR" -X "$1" "$API$2" -H 'Accept: application/json' -H "Origin: http://$HOST" -H "Referer: http://$HOST/" \
    -H "X-XSRF-TOKEN: $xsrf" -H 'Content-Type: application/json' ${3:+-d "$3"}
}

step "health"
curl -fsS "$API/health/ready" >/dev/null || fail "API not ready"

step "setup"
curl -fsS -c "$JAR" "$BASE/sanctum/csrf-cookie" -H "Origin: http://$HOST" >/dev/null
req POST /setup "{\"name\":\"Smoke\",\"email\":\"$EMAIL\",\"password\":\"smoke-password-123\",\"password_confirmation\":\"smoke-password-123\",\"workspace_name\":\"Smoke $SUFFIX\"}" >/dev/null
WS=$(req GET /user | jq -r '.data.workspaces[0].id')
[ -n "$WS" ] && [ "$WS" != null ] || fail "no workspace"

step "monitor (published, 30s)"
MID=$(req POST "/workspaces/$WS/monitors" '{"name":"Smoke target","url":"https://example.com/","interval_seconds":30,"published":true}' | jq -r '.data.id')

step "probe token"
TOKEN=$($ARTISAN probes:create "smoke-$SUFFIX" | tail -1 | tr -d '\r')
[ -n "$TOKEN" ] || fail "no probe token"

report() { # outcome; leases whatever is due and reports it. Prints how many results were accepted.
  local jobs n=0 run attempt err='null' code='null'
  [ "$1" = down ] && err='"status"' && code=500
  [ "$1" = up ] && code=200
  [ "$1" = unknown ] && err='"blocked"'
  jobs=$(curl -fsS "$API/probes/jobs?wait=0" -H "Authorization: Bearer $TOKEN" -H 'Accept: application/json')
  for row in $(echo "$jobs" | jq -c '.data[]'); do
    run=$(echo "$row" | jq -r '.run_id'); attempt=$(echo "$row" | jq -r '.attempt')
    curl -fsS -o /dev/null -X POST "$API/probes/results" -H "Authorization: Bearer $TOKEN" -H 'Accept: application/json' -H 'Content-Type: application/json' \
      -d "{\"run_id\":\"$run\",\"attempt\":$attempt,\"outcome\":\"$1\",\"error_class\":$err,\"status_code\":$code,\"observed_at\":\"$(date -u +%FT%TZ)\",\"dns_ms\":1,\"connect_ms\":1,\"tls_ms\":1,\"ttfb_ms\":1,\"total_ms\":5}" && n=$((n + 1))
  done
  echo "$n"
}
state() { req GET "/workspaces/$WS/monitors/$MID" | jq -r '.data.state'; }
wait_for() { # description, command that succeeds when satisfied, timeout seconds; keeps reporting $OUTCOME meanwhile
  local end=$((SECONDS + $3))
  while [ $SECONDS -lt $end ]; do
    report "$OUTCOME" >/dev/null
    if eval "$2"; then return 0; fi
    sleep 3
  done
  fail "timed out: $1 (state: $(state))"
}

step "healthy first: up, and an unknown result must not change state"
OUTCOME=up; wait_for "monitor up" '[ "$(state)" = up ]' 120
OUTCOME=unknown; sleep 35; report unknown >/dev/null
[ "$(state)" = up ] || fail "unknown changed the state"
[ "$(req GET "/workspaces/$WS/incidents" | jq '.data | length')" = 0 ] || fail "unknown opened an incident"

step "subscriber (confirmation mail goes through the queue)"
curl -fsS -X POST "$API/status/$WS/subscribers" -H 'Content-Type: application/json' -H 'Accept: application/json' -d '{"email":"sub-'"$SUFFIX"'@example.test"}' >/dev/null
for _ in $(seq 1 20); do
  CONFIRM=$($MAIL_LOG | grep -o "action=confirm&token=[A-Za-z0-9_.-]*" | tail -1 | sed 's/.*token=//' || true)
  [ -n "$CONFIRM" ] && break
  sleep 2
done
[ -n "${CONFIRM:-}" ] || fail "no confirmation mail in the log (is the queue worker running?)"
curl -fsS -X POST "$API/status-subscriptions/confirm" -H 'Content-Type: application/json' -H 'Accept: application/json' -d "{\"token\":\"$CONFIRM\"}" >/dev/null || fail "confirm failed"

step "failing: incident opens and the public page says down"
OUTCOME=down; wait_for "incident open" '[ "$(req GET "/workspaces/$WS/incidents?status=open" | jq ".data | length")" = 1 ]' 240
[ "$(state)" = down ] || fail "monitor not down"
curl -fsS "$API/status/$WS" | jq -e '.data.components[0].state == "down"' >/dev/null || fail "status page does not show down"

step "recovering: incident resolves"
OUTCOME=up; wait_for "incident resolved" '[ "$(req GET "/workspaces/$WS/incidents?status=open" | jq ".data | length")" = 0 ]' 240
curl -fsS "$API/status/$WS" | jq -e '.data.components[0].state == "ok"' >/dev/null || fail "status page does not show operational"

step "mail"
sleep 10
LOG=$($MAIL_LOG)
for s in "Confirm" "Outage: " "Resolved: "; do echo "$LOG" | grep -q "$s" || fail "no mail with '$s' in the log (is the queue worker running?)"; done

echo; echo "SMOKE OK"
