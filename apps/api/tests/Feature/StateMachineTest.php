<?php

namespace Tests\Feature;

use App\Models\CheckRun;
use App\Models\Incident;
use App\Models\IncidentEvent;
use App\Models\MaintenanceWindow;
use App\Models\StatusSubscriber;
use App\Notifications\StatusIncidentNotification;
use Illuminate\Support\Facades\Notification;
use App\Models\Monitor;
use App\Models\MonitorCheck;
use App\Models\MonitorStateEvent;
use App\Models\Probe;
use App\Models\Workspace;
use App\Monitoring\Availability;
use App\Monitoring\ProbeQueue;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StateMachineTest extends TestCase
{
    use RefreshDatabase;

    private CarbonImmutable $t0;

    private Probe $probe;

    private Monitor $m;

    protected function setUp(): void
    {
        parent::setUp();
        $this->t0 = CarbonImmutable::parse('2026-01-01 00:00:00');
        $this->travelTo($this->t0);
        [$this->probe] = Probe::issue('local');
        $this->m = Monitor::create(['workspace_id' => Workspace::create(['name' => 'Acme'])->id, 'name' => 'Site', 'url' => 'https://example.com']);
    }

    /** Posts one result for a freshly leased run scheduled at $t0 + $slot seconds. */
    private function report(string $c, int $slot, array $run = [], int $ms = 0): ?string
    {
        $at = $this->t0->addSeconds($slot);
        $r = CheckRun::create($run + ['monitor_id' => $this->m->id, 'scheduled_at' => $at, 'revision' => 1, 'deadline_at' => $at->addHour(),
            'status' => 'leased', 'probe_id' => $this->probe->id, 'attempt' => 1, 'lease_expires_at' => $at->addHour()]);
        $d = ['run_id' => $r->id, 'attempt' => 1, 'outcome' => ['U' => 'up', 'D' => 'down', '?' => 'unknown'][$c], 'observed_at' => $at,
            'dns_ms' => 0, 'connect_ms' => 0, 'tls_ms' => 0, 'ttfb_ms' => 0, 'total_ms' => $ms];

        return (new ProbeQueue)->record($this->probe, $d, $at);
    }

    private function feed(string $seq): void
    {
        foreach (str_split($seq) as $i => $c) {
            $this->report($c, $i * 60);
        }
    }

    private function state(): string
    {
        return $this->m->fresh()->current_state;
    }

    private function moves(): array
    {
        return MonitorStateEvent::orderBy('effective_at')->orderBy('id')->get()->map(fn ($e) => "$e->old_state>$e->new_state")->all();
    }

    public function test_one_failure_then_success_clears_suspicion_without_an_incident(): void
    {
        $this->feed('UDU');
        $this->assertSame('up', $this->state());
        $this->assertSame(0, Incident::count());
        $this->assertSame(['pending>up', 'up>suspect', 'suspect>up'], $this->moves());
    }

    public function test_three_failures_open_one_incident_backdated_to_the_first(): void
    {
        $this->feed('UDDD');
        $i = Incident::sole();
        $this->assertSame('down', $this->state());
        $this->assertSame('open', $i->status);
        $this->assertEquals($this->t0->addSeconds(60), $i->started_at);
        $this->assertSame('down', MonitorStateEvent::where('new_state', 'down')->sole()->new_state);
        $this->assertEquals($this->t0->addSeconds(60), MonitorStateEvent::where('new_state', 'down')->sole()->effective_at);
    }

    public function test_failure_during_recovery_goes_back_to_down_with_the_same_incident(): void
    {
        $this->feed('DDDUD');
        $this->assertSame('down', $this->state());
        $this->assertSame(1, Incident::count());
        $this->assertSame('open', Incident::sole()->status);
    }

    public function test_two_successes_resolve_effective_from_the_first_success(): void
    {
        $this->feed('DDDUU');
        $i = Incident::sole();
        $this->assertSame('resolved', $i->status);
        $this->assertEquals($this->t0->addSeconds(180), $i->resolved_at);
        $this->assertSame('up', $this->state());
        $this->assertSame(['pending>suspect', 'suspect>down', 'down>recovering', 'recovering>up'], $this->moves());
        $this->assertSame(['opened', 'resolved'], $i->events()->orderBy('occurred_at')->pluck('transition')->all());
    }

    public function test_unknown_outcomes_change_nothing(): void
    {
        $this->report('?', 0);
        $this->assertSame('pending', $this->state());
        $this->assertNull($this->m->fresh()->last_observed_at);

        $this->report('D', 60);
        $this->report('D', 120);
        $this->report('?', 180);
        $this->assertSame(2, $this->m->fresh()->consecutive_failures);
        $this->report('D', 240);
        $this->assertSame(1, Incident::count());
        $this->assertSame(2, MonitorCheck::where('outcome', 'unknown')->count(), 'unknown is still recorded');
    }

    public function test_late_result_is_recorded_but_does_not_change_state(): void
    {
        $this->report('U', 600);
        $this->assertSame('recorded', $this->report('D', 300)); // older slot arrives after a newer one
        $this->assertSame('up', $this->state());
        $this->assertSame(0, $this->m->fresh()->consecutive_failures);
        $this->assertSame(2, MonitorCheck::count());
    }

    public function test_future_dated_probe_clock_does_not_freeze_the_monitor(): void
    {
        $at = $this->t0;
        $r = CheckRun::create(['monitor_id' => $this->m->id, 'scheduled_at' => $at, 'revision' => 1, 'deadline_at' => $at->addHour(),
            'status' => 'leased', 'probe_id' => $this->probe->id, 'attempt' => 1, 'lease_expires_at' => $at->addHour()]);
        (new ProbeQueue)->record($this->probe, ['run_id' => $r->id, 'attempt' => 1, 'outcome' => 'up', 'observed_at' => $at->addYears(5),
            'dns_ms' => 0, 'connect_ms' => 0, 'tls_ms' => 0, 'ttfb_ms' => 0, 'total_ms' => 0], $at);
        $this->assertEquals($at, $this->m->fresh()->last_observed_at, 'clamped to now');

        $this->report('D', 60);
        $this->assertSame('suspect', $this->state());
    }

    public function test_counters_survive_months_of_healthy_checks(): void
    {
        $this->m->forceFill(['current_state' => 'up', 'consecutive_successes' => 40000])->save(); // beyond smallint
        $this->report('U', 0);
        $this->assertSame(40001, $this->m->fresh()->consecutive_successes);
    }

    public function test_duplicate_post_is_not_counted_twice(): void
    {
        $at = $this->t0;
        $r = CheckRun::create(['monitor_id' => $this->m->id, 'scheduled_at' => $at, 'revision' => 1, 'deadline_at' => $at->addHour(),
            'status' => 'leased', 'probe_id' => $this->probe->id, 'attempt' => 1, 'lease_expires_at' => $at->addHour()]);
        $d = ['run_id' => $r->id, 'attempt' => 1, 'outcome' => 'down', 'observed_at' => $at, 'dns_ms' => 0, 'connect_ms' => 0, 'tls_ms' => 0, 'ttfb_ms' => 0, 'total_ms' => 0];
        $this->assertSame('recorded', (new ProbeQueue)->record($this->probe, $d, $at));
        $this->assertSame('conflict', (new ProbeQueue)->record($this->probe, $d, $at));
        $this->assertSame(1, $this->m->fresh()->consecutive_failures);
    }

    public function test_result_for_an_old_revision_is_recorded_but_ignored(): void
    {
        $this->m->forceFill(['revision' => 2])->save();
        $this->report('D', 0, ['revision' => 1]);
        $this->assertSame('pending', $this->state());
        $this->assertSame(1, MonitorCheck::count());
    }

    public function test_failure_schedules_one_future_dated_retry_that_cannot_be_leased_early(): void
    {
        $this->report('D', 0);
        $retry = CheckRun::where('purpose', 'retry')->sole();
        $this->assertEquals($this->t0->addSeconds(10), $retry->scheduled_at);
        $this->assertTrue($retry->deadline_at > $retry->scheduled_at->addSeconds(25), 'deadline counts from the retry slot');

        $q = new ProbeQueue;
        $this->assertSame([], $q->lease($this->probe, 5, $this->t0->addSeconds(5)));
        $this->report('D', 1); // second failure while a retry is pending must not stack another
        $this->assertSame(1, CheckRun::where('purpose', 'retry')->count());
        $this->assertCount(1, $q->lease($this->probe, 5, $this->t0->addSeconds(11)));
    }

    public function test_effective_state_is_unknown_after_a_gap_over_twice_the_interval(): void
    {
        $this->report('U', 0);
        $m = $this->m->fresh();
        $this->assertSame('up', $m->effectiveState($this->t0->addSeconds(120)));
        $this->assertSame('unknown', $m->effectiveState($this->t0->addSeconds(121)));
        $this->assertSame('pending', $this->m->forceFill(['current_state' => 'pending'])->effectiveState($this->t0->addYear()));
    }

    public function test_only_one_unresolved_incident_per_monitor_and_condition(): void
    {
        $row = ['workspace_id' => $this->m->workspace_id, 'monitor_id' => $this->m->id, 'started_at' => $this->t0];
        Incident::create($row + ['status' => 'acknowledged']);
        $this->expectException(QueryException::class);
        Incident::create($row);
    }

    public function test_availability_counts_only_known_time_and_never_reports_100_for_nothing(): void
    {
        $this->assertNull(Availability::compute([], 120, [], 0, 1000)['uptime_pct']);

        // Observations at 0,60 then a gap: 60 covered by the first, 120 (cap) by the second, rest unknown.
        $r = Availability::compute([0, 60], 120, [], 0, 600);
        $this->assertSame([180, 420, 100.0], [$r['known_seconds'], $r['unknown_seconds'], $r['uptime_pct']]);

        // 60s of that known time was spent in down.
        $r = Availability::compute([0, 60], 120, [[100, 160]], 0, 600);
        $this->assertSame([180, 60, round(120 / 180 * 100, 3)], [$r['known_seconds'], $r['downtime_seconds'], $r['uptime_pct']]);
        $this->assertSame(30.0, $r['coverage_pct']);
    }

    public function test_availability_from_recorded_state_and_checks(): void
    {
        $this->feed('UDDDUU'); // down from slot 120 until recovery at slot 240? D at 60 is the first failure
        $r = Availability::forMonitor($this->m->fresh(), $this->t0, $this->t0->addSeconds(360));
        $this->assertSame(180.0, (float) $r['downtime_seconds'], 'down from the first failure (60s) to first success (240s)');
        $this->assertLessThan(100, $r['uptime_pct']);
    }

    public function test_slow_checks_degrade_and_fast_ones_recover_without_an_incident(): void
    {
        $this->m->update(['latency_threshold_ms' => 500]);
        foreach ([900, 900, 100] as $i => $ms) { // slow streak broken before 3
            $this->report('U', $i * 60, ms: $ms);
        }
        $this->assertSame('up', $this->state());

        foreach ([900, 900, 900] as $i => $ms) {
            $this->report('U', (3 + $i) * 60, ms: $ms);
        }
        $this->assertSame('degraded', $this->state());

        $this->report('U', 6 * 60, ms: 100);
        $this->assertSame('degraded', $this->state(), 'one fast check is below recovery_threshold');
        $this->report('U', 7 * 60, ms: 100);
        $this->assertSame('up', $this->state());
        $this->assertSame(0, Incident::count());
    }

    public function test_degraded_is_off_without_a_threshold_and_is_not_downtime(): void
    {
        $this->report('U', 0, ms: 99999);
        $this->report('U', 60, ms: 99999);
        $this->report('U', 120, ms: 99999);
        $this->assertSame('up', $this->state());

        $this->m->update(['latency_threshold_ms' => 1]);
        $this->feedSlow(3, 180);
        $this->assertSame('degraded', $this->state());
        $r = Availability::forMonitor($this->m->fresh(), $this->t0, $this->t0->addSeconds(360));
        $this->assertSame(0, $r['downtime_seconds']);
    }

    private function feedSlow(int $n, int $from): void
    {
        for ($i = 0; $i < $n; $i++) {
            $this->report('U', $from + $i * 60, ms: 50);
        }
    }

    public function test_failure_from_degraded_goes_suspect(): void
    {
        $this->m->update(['latency_threshold_ms' => 1]);
        $this->feedSlow(3, 0);
        $this->report('D', 180);
        $this->assertSame('suspect', $this->state());
    }

    public function test_paused_time_is_excluded_from_availability(): void
    {
        // Observations at 0 and 60 cover 0..180 (cap 120). Paused 100..300 removes 80s of that and 200s of the 600s window.
        $r = Availability::compute([0, 60], 120, [], 0, 600, [[100, 300]]);
        $this->assertSame([400, 100, 100.0], [$r['window_seconds'], $r['known_seconds'], $r['uptime_pct']]);
        $this->assertSame(300, $r['unknown_seconds']);
    }

    public function test_pause_and_resume_events_become_excluded_time(): void
    {
        $this->feed('UU');
        MonitorStateEvent::create(['monitor_id' => $this->m->id, 'old_state' => 'up', 'new_state' => 'paused', 'effective_at' => $this->t0->addSeconds(100), 'reason' => 't']);
        MonitorStateEvent::create(['monitor_id' => $this->m->id, 'old_state' => 'paused', 'new_state' => 'pending', 'effective_at' => $this->t0->addSeconds(300), 'reason' => 't']);
        $r = Availability::forMonitor($this->m->fresh(), $this->t0, $this->t0->addSeconds(600));
        $this->assertSame([400, 100], [$r['window_seconds'], $r['known_seconds']]);
    }

    public function test_after_a_manual_resolve_recovery_adds_nothing_and_a_new_outage_opens_a_new_incident(): void
    {
        $this->feed('UDDD');
        $first = Incident::sole();
        $first->update(['status' => 'resolved', 'resolved_at' => $this->t0->addSeconds(200)]);

        $this->assertSame('down', $this->state(), 'the monitor itself is still down');
        foreach ([4, 5] as $i) {
            $this->report('U', $i * 60);
        }
        $this->assertSame('up', $this->state());
        $this->assertSame(1, Incident::count());
        $this->assertSame(0, IncidentEvent::where('transition', 'resolved')->count());

        foreach ([6, 7, 8] as $i) {
            $this->report('D', $i * 60);
        }
        $this->assertSame(2, Incident::count());
        $this->assertSame('open', Incident::where('id', '<>', $first->id)->sole()->status);
    }

    public function test_failures_during_maintenance_open_no_incident(): void
    {
        MaintenanceWindow::create(['monitor_id' => $this->m->id, 'starts_at' => $this->t0->subMinute(), 'ends_at' => $this->t0->addMinutes(10)]);
        $this->feed('DDDD'); // slots 0..180s, all inside the window
        $this->assertSame('pending', $this->state());
        $this->assertSame(0, Incident::count());

        $this->report('D', 20 * 60); // after the window: counts again
        $this->assertSame('suspect', $this->state());
    }

    public function test_incident_open_and_recovery_email_confirmed_subscribers(): void
    {
        Notification::fake();
        $this->m->update(['published' => true]);
        StatusSubscriber::create(['workspace_id' => $this->m->workspace_id, 'email' => 'fan@example.com', 'confirmed_at' => now()]);

        $this->feed('DDD'); // opens the incident through the real state machine
        Notification::assertSentOnDemand(StatusIncidentNotification::class, fn ($n) => ! $n->resolved && $n->title === 'Site outage');

        $this->report('U', 600);
        $this->report('U', 660);
        Notification::assertSentOnDemand(StatusIncidentNotification::class, fn ($n) => $n->resolved);
    }
}
