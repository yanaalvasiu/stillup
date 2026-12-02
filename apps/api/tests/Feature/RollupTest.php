<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\CheckRun;
use App\Models\Monitor;
use App\Models\MonitorCheck;
use App\Models\MonitorStateEvent;
use App\Models\Probe;
use App\Models\User;
use App\Models\Workspace;
use App\Monitoring\Availability;
use App\Monitoring\ProbeQueue;
use App\Monitoring\Rollups;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RollupTest extends TestCase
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

    /** Records one result for a run scheduled at $t0 + $slot seconds, delivered at $now (default: on time). */
    private function report(string $c, int $slot, array $run = [], ?CarbonImmutable $now = null, ?CarbonImmutable $observed = null, int $ms = 100): void
    {
        $at = $this->t0->addSeconds($slot);
        $r = CheckRun::create($run + ['monitor_id' => $this->m->id, 'scheduled_at' => $at, 'revision' => 1, 'deadline_at' => $at->addDay(),
            'status' => 'leased', 'probe_id' => $this->probe->id, 'attempt' => 1, 'lease_expires_at' => $at->addDay()]);
        (new ProbeQueue)->record($this->probe, ['run_id' => $r->id, 'attempt' => 1, 'outcome' => ['U' => 'up', 'D' => 'down'][$c],
            'observed_at' => $observed ?? $at, 'dns_ms' => 0, 'connect_ms' => 0, 'tls_ms' => 0, 'ttfb_ms' => 0, 'total_ms' => $ms], $now ?? $at);
    }

    private function rows(string $period): array
    {
        return DB::table('monitor_rollups')->where('period', $period)->orderBy('bucket_start')->get()->all();
    }

    public function test_hourly_rows_add_up_to_the_raw_answer_and_the_day_is_their_sum(): void
    {
        // A check a minute for 2.5 hours, a failure stretch across the first hour boundary, and a pause.
        foreach (range(0, 150) as $i) {
            $this->report($i >= 58 && $i <= 64 ? 'D' : 'U', $i * 60);
        }
        MonitorStateEvent::create(['monitor_id' => $this->m->id, 'old_state' => 'up', 'new_state' => 'paused', 'effective_at' => $this->t0->addSeconds(7500), 'reason' => 't']);
        MonitorStateEvent::create(['monitor_id' => $this->m->id, 'old_state' => 'paused', 'new_state' => 'pending', 'effective_at' => $this->t0->addSeconds(8100), 'reason' => 't']);

        $this->travelTo($this->t0->addDay()->addHour());
        (new Rollups)->run(CarbonImmutable::now());

        $raw = Availability::forMonitor($this->m->fresh(), $this->t0, $this->t0->addDay());
        $hours = $this->rows('hour');
        $this->assertCount(25, $hours); // hours 0 to 24; the 25th is empty
        foreach (['window_seconds', 'known_seconds', 'downtime_seconds'] as $k) {
            $this->assertSame($raw[$k], (int) array_sum(array_map(fn ($h) => $h->$k, array_slice($hours, 0, 24))), $k);
        }
        $this->assertGreaterThan(0, $raw['downtime_seconds']);
        $this->assertSame(86400 - 600, $raw['window_seconds'], 'paused time leaves the window');

        [$day] = $this->rows('day');
        $this->assertSame(
            [$raw['window_seconds'], $raw['known_seconds'], $raw['downtime_seconds']],
            [$day->window_seconds, $day->known_seconds, $day->downtime_seconds],
        );
        $this->assertSame(151, $day->checks_up + $day->checks_down);
    }

    public function test_a_late_accepted_result_changes_its_bucket_on_the_next_run(): void
    {
        $this->report('U', 0);
        $this->report('U', 60);
        $this->travelTo($this->t0->addHours(2)->addMinutes(30));
        $rollups = new Rollups;
        $rollups->run(CarbonImmutable::now());
        $this->assertSame(2, $this->rows('hour')[0]->checks_up);

        // Slot 00:10 is delivered at 02:30, inside the trailing window and its lease.
        $this->report('U', 600, now: CarbonImmutable::now());
        $rollups->run(CarbonImmutable::now());
        $this->assertSame(3, $this->rows('hour')[0]->checks_up, 'clamped to its slot, the bucket is recomputed');
    }

    public function test_observed_time_is_clamped_between_the_slot_and_ingest(): void
    {
        $this->report('U', 600, now: $this->t0->addSeconds(630), observed: $this->t0->subYear());
        $this->report('U', 1200, now: $this->t0->addSeconds(1230), observed: $this->t0->addYears(5));
        $c = MonitorCheck::orderBy('clamped_at')->get();
        $this->assertEquals($this->t0->addSeconds(600), $c[0]->clamped_at);
        $this->assertEquals($this->t0->addSeconds(1230), $c[1]->clamped_at);
    }

    public function test_confirmation_retries_are_not_availability_samples(): void
    {
        $this->report('U', 0, ['purpose' => 'retry']);
        $r = Availability::forMonitor($this->m->fresh(), $this->t0, $this->t0->addHour());
        $this->assertSame([0, null], [$r['known_seconds'], $r['uptime_pct']]);
    }

    public function test_prune_keeps_unrolled_data_and_a_rerun_leaves_pruned_hours_alone(): void
    {
        $this->report('U', 0);
        $this->report('D', 60);
        $this->travelTo($this->t0->addDays(40));
        $runs = CheckRun::count();
        (new Rollups)->prune(CarbonImmutable::now());
        $this->assertSame($runs, CheckRun::count(), 'no rollup yet, so nothing may be deleted');

        $rollups = new Rollups;
        $rollups->run(CarbonImmutable::now());
        $before = $this->rows('hour')[0];
        $rollups->prune(CarbonImmutable::now());
        $this->assertSame([0, 0], [CheckRun::where('status', 'completed')->count(), MonitorCheck::count()]);

        $rollups->run(CarbonImmutable::now());
        $this->assertEquals($before, $this->rows('hour')[0]);
        $this->assertSame(1, $before->checks_up);
        $this->assertSame(1, $before->checks_down);
    }

    public function test_rollups_endpoint_is_for_members_and_range_bounded(): void
    {
        $this->report('U', 0);
        $this->travelTo($this->t0->addHours(2));
        (new Rollups)->run(CarbonImmutable::now());
        $u = User::factory()->create();
        Workspace::find($this->m->workspace_id)->members()->create(['user_id' => $u->id, 'role' => Role::Viewer]);
        $url = '/api/v1/workspaces/'.$this->m->workspace_id.'/monitors/'.$this->m->id.'/rollups';

        $this->actingAs(User::factory()->create())->getJson("$url?period=hour")->assertNotFound();
        $res = $this->actingAs($u)->getJson("$url?period=hour&from=2026-01-01T00:00:00Z&to=2026-01-01T02:00:00Z")->assertOk();
        $this->assertSame(2, count($res->json('data')));
        $res->assertJsonPath('data.0.checks_up', 1)->assertJsonPath('data.0.latency_avg_ms', 100);
        $this->actingAs($u)->getJson("$url?period=hour&from=2026-01-01T00:00:00Z&to=2026-03-01T00:00:00Z")->assertStatus(422);
        $this->actingAs($u)->getJson("$url?period=week")->assertStatus(422);
    }
}
