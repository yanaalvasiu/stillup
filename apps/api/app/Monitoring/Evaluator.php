<?php

namespace App\Monitoring;

use App\Models\CheckRun;
use App\Models\Incident;
use App\Models\IncidentEvent;
use App\Models\MaintenanceWindow;
use App\Models\Monitor;
use App\Models\MonitorCheck;
use App\Models\MonitorStateEvent;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Moves a monitor through pending/up/suspect/down/recovering from up/down observations.
 * Runs inside the ingest transaction with the run already locked; it locks the monitor next
 * (run, then monitor, everywhere). `unknown` outcomes and expired runs never reach it.
 */
class Evaluator
{
    /** Seconds between confirmation attempts after a failure. */
    public const RETRY_AFTER = 10;

    public function apply(CheckRun $run, MonitorCheck $check, CarbonImmutable $now): void
    {
        $m = Monitor::whereKey($run->monitor_id)->lock('for update')->first();
        // Paused or disabled monitors keep recording checks but never change state.
        if (! $m->enabled || $check->outcome === 'unknown' || $run->revision !== $m->revision) {
            return;
        }
        // Order by the server-owned slot, not the probe's clock: a late result cannot overwrite newer state.
        if ($m->last_scheduled_at && $run->scheduled_at <= $m->last_scheduled_at) {
            return;
        }
        $at = $check->clamped_at;
        // A failure during a maintenance window is expected: no suspicion, no incident, no state change. Passing checks still count.
        if ($check->outcome === 'down' && MaintenanceWindow::where('monitor_id', $m->id)->where('starts_at', '<=', $at)->where('ends_at', '>', $at)->exists()) {
            return;
        }
        $m->last_scheduled_at = $run->scheduled_at;
        $m->last_observed_at = $at;

        $check->outcome === 'down' ? $this->failure($m, $run, $at) : $this->success($m, $run, $at, $check->total_ms);
        $m->save();
    }

    private function failure(Monitor $m, CheckRun $run, CarbonImmutable $at): void
    {
        $m->consecutive_successes = $m->consecutive_slow = $m->consecutive_fast = 0;
        $m->first_success_at = null;
        $m->consecutive_failures++;
        if ($m->consecutive_failures === 1) {
            $m->first_failure_at = $at;
        }

        if (in_array($m->current_state, ['down', 'recovering'], true)) {
            $this->move($m, 'down', $at, 'failure after recovery start', $run); // incident stays open
        } elseif ($m->consecutive_failures >= $m->failure_threshold) {
            $this->open($m, $run); // backdated to the first failure
        } else {
            $this->move($m, 'suspect', $at, 'first failure', $run);
            $this->scheduleRetry($m, $at);
        }
    }

    private function success(Monitor $m, CheckRun $run, CarbonImmutable $at, ?int $totalMs): void
    {
        $m->consecutive_failures = 0;
        $m->first_failure_at = null;
        $m->consecutive_successes++;
        if ($m->consecutive_successes === 1) {
            $m->first_success_at = $at;
        }

        if (! in_array($m->current_state, ['down', 'recovering'], true)) {
            $this->latency($m, $run, $at, $totalMs); // also clears suspicion
        } elseif ($m->consecutive_successes >= $m->recovery_threshold) {
            $this->resolve($m, $run);
        } else {
            $this->move($m, 'recovering', $at, 'first success', $run);
        }
    }

    /** Up or degraded for a passing check: degraded after degraded_threshold slow checks in a row, back to up after recovery_threshold fast ones. */
    private function latency(Monitor $m, CheckRun $run, CarbonImmutable $at, ?int $totalMs): void
    {
        $slow = $m->latency_threshold_ms !== null && $totalMs !== null && $totalMs > $m->latency_threshold_ms;
        $m->consecutive_slow = $slow ? $m->consecutive_slow + 1 : 0;
        $m->consecutive_fast = $slow ? 0 : $m->consecutive_fast + 1;

        if ($m->current_state === 'degraded') {
            if ($m->consecutive_fast >= $m->recovery_threshold) {
                $this->move($m, 'up', $at, 'latency recovered', $run);
            }
        } elseif ($m->consecutive_slow >= $m->degraded_threshold) {
            $this->move($m, 'degraded', $at, 'latency threshold reached', $run);
        } else {
            $this->move($m, 'up', $at, 'check passed', $run);
        }
    }

    private function open(Monitor $m, CheckRun $run): void
    {
        $started = $m->first_failure_at;
        // Reuse an unresolved incident (e.g. a monitor resumed from pause while down) instead of tripping the unique index.
        if (! Incident::where('monitor_id', $m->id)->where('condition', 'down')->where('status', '<>', 'resolved')->exists()) {
            $incident = Incident::create(['workspace_id' => $m->workspace_id, 'monitor_id' => $m->id, 'condition' => 'down', 'started_at' => $started]);
            IncidentEvent::create(['incident_id' => $incident->id, 'transition' => 'opened', 'occurred_at' => $started]);
            StatusNotifier::incident($incident, false);
            AlertOutbox::enqueue($incident, 'opened', $m, CarbonImmutable::now());
        }
        $this->move($m, 'down', $started, 'failure threshold reached', $run);
    }

    private function resolve(Monitor $m, CheckRun $run): void
    {
        $effective = $m->first_success_at; // recovery counts from the first success
        $incident = Incident::where('monitor_id', $m->id)->where('condition', 'down')->where('status', '<>', 'resolved')->first();
        $incident?->update(['status' => 'resolved', 'resolved_at' => $effective]);
        if ($incident) {
            IncidentEvent::create(['incident_id' => $incident->id, 'transition' => 'resolved', 'occurred_at' => $effective]);
            StatusNotifier::incident($incident, true);
            AlertOutbox::enqueue($incident, 'resolved', $m, CarbonImmutable::now());
        }
        $this->move($m, 'up', $effective, 'recovery threshold reached', $run);
    }

    /** The one place state events are written. $run is null for manual transitions (pause, resume). */
    public function move(Monitor $m, string $to, CarbonImmutable $effective, string $reason, ?CheckRun $run = null): void
    {
        if ($m->current_state === $to) {
            return;
        }
        MonitorStateEvent::create([
            'monitor_id' => $m->id, 'old_state' => $m->current_state, 'new_state' => $to,
            'effective_at' => $effective, 'reason' => $reason, 'check_run_id' => $run?->id,
        ]);
        $m->current_state = $to;
    }

    /** One confirmation attempt at a time. A colliding regular slot simply serves as the confirmation. */
    private function scheduleRetry(Monitor $m, CarbonImmutable $at): void
    {
        $pending = CheckRun::where('monitor_id', $m->id)->where('purpose', 'retry')->whereIn('status', ['queued', 'leased'])->exists();
        if ($pending) {
            return;
        }
        $when = $at->addSeconds(self::RETRY_AFTER)->startOfSecond();
        CheckRun::insertOrIgnore([
            'id' => (string) Str::ulid(), 'monitor_id' => $m->id, 'scheduled_at' => $when, 'revision' => $m->revision,
            'deadline_at' => Scheduler::deadline($when, $m->timeout_ms), 'status' => 'queued', 'purpose' => 'retry',
            'created_at' => $at, 'updated_at' => $at,
        ]);
    }
}
