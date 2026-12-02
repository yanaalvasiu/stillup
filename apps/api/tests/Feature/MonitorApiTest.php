<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\CheckRun;
use App\Models\Incident;
use App\Models\Monitor;
use App\Models\MonitorCheck;
use App\Models\MonitorStateEvent;
use App\Models\Probe;
use App\Models\User;
use App\Models\Workspace;
use App\Monitoring\ProbeQueue;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MonitorApiTest extends TestCase
{
    use RefreshDatabase;

    private Workspace $ws;

    private Probe $probe;

    private CarbonImmutable $t0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->t0 = CarbonImmutable::parse('2026-01-01 00:00:00');
        $this->travelTo($this->t0);
        $this->ws = Workspace::create(['name' => 'Acme']);
        [$this->probe] = Probe::issue('local');
    }

    private function as(Role $role, ?Workspace $ws = null): User
    {
        $u = User::factory()->create();
        ($ws ?? $this->ws)->members()->create(['user_id' => $u->id, 'role' => $role]);

        return $u;
    }

    private function base(?Workspace $ws = null): string
    {
        return '/api/v1/workspaces/'.($ws ?? $this->ws)->id.'/monitors';
    }

    private function monitor(array $o = [], ?Workspace $ws = null): Monitor
    {
        return Monitor::create($o + ['workspace_id' => ($ws ?? $this->ws)->id, 'name' => 'Site', 'url' => 'https://example.com', 'next_check_at' => $this->t0]);
    }

    private function report(Monitor $m, string $c, int $slot): void
    {
        $at = $this->t0->addSeconds($slot);
        $r = CheckRun::create(['monitor_id' => $m->id, 'scheduled_at' => $at, 'revision' => $m->fresh()->revision, 'deadline_at' => $at->addHour(),
            'status' => 'leased', 'probe_id' => $this->probe->id, 'attempt' => 1, 'lease_expires_at' => $at->addHour()]);
        (new ProbeQueue)->record($this->probe, ['run_id' => $r->id, 'attempt' => 1, 'outcome' => ['U' => 'up', 'D' => 'down'][$c], 'observed_at' => $at,
            'dns_ms' => 0, 'connect_ms' => 0, 'tls_ms' => 0, 'ttfb_ms' => 0, 'total_ms' => 5], $at);
    }

    // --- authorization and tenancy ---

    public function test_non_members_and_unauthenticated_are_refused_everywhere(): void
    {
        $m = $this->monitor();
        $outsider = User::factory()->create();
        $this->getJson($this->base())->assertUnauthorized();
        foreach ([['get', ''], ['post', ''], ['get', "/$m->id"], ['patch', "/$m->id"], ['delete', "/$m->id"], ['post', "/$m->id/pause"], ['post', "/$m->id/resume"], ['get', "/$m->id/checks"]] as [$verb, $path]) {
            $this->actingAs($outsider, 'sanctum')->json($verb, $this->base().$path, ['name' => 'x', 'url' => 'https://x.test'])->assertNotFound();
        }
        $this->assertSame(1, Monitor::count());
    }

    public function test_viewers_read_but_cannot_write_anything(): void
    {
        $m = $this->monitor();
        $viewer = $this->as(Role::Viewer);
        $this->actingAs($viewer, 'sanctum');
        $this->getJson($this->base())->assertOk()->assertJsonCount(1, 'data');
        $this->getJson($this->base()."/$m->id")->assertOk();
        $this->getJson($this->base()."/$m->id/checks")->assertOk();

        $this->postJson($this->base(), ['name' => 'x', 'url' => 'https://x.test'])->assertForbidden();
        $this->patchJson($this->base()."/$m->id", ['name' => 'x'])->assertForbidden();
        $this->postJson($this->base()."/$m->id/pause")->assertForbidden();
        $this->postJson($this->base()."/$m->id/resume")->assertForbidden();
        $this->deleteJson($this->base()."/$m->id")->assertForbidden();
        $this->assertSame(['Site', true], [$m->fresh()->name, $m->fresh()->enabled]);
    }

    public function test_another_workspaces_monitor_is_not_reachable_through_my_path(): void
    {
        $other = Workspace::create(['name' => 'Other']);
        $theirs = $this->monitor([], $other);
        $this->actingAs($this->as(Role::Owner), 'sanctum');

        $this->getJson($this->base()."/$theirs->id")->assertNotFound();
        $this->patchJson($this->base()."/$theirs->id", ['name' => 'pwn'])->assertNotFound();
        $this->deleteJson($this->base()."/$theirs->id")->assertNotFound();
        $this->postJson($this->base()."/$theirs->id/pause")->assertNotFound();
        $this->getJson($this->base())->assertJsonCount(0, 'data');
        $this->assertSame('Site', $theirs->fresh()->name);
    }

    // --- create and validate ---

    public function test_create_queues_the_first_check_and_ignores_server_owned_fields(): void
    {
        $this->actingAs($this->as(Role::Editor), 'sanctum');
        $res = $this->postJson($this->base(), [
            'name' => 'Home', 'url' => 'https://example.com/health', 'current_state' => 'down', 'revision' => 9,
            'consecutive_failures' => 5, 'workspace_id' => Workspace::create(['name' => 'Evil'])->id, 'next_check_at' => '2030-01-01',
        ])->assertCreated();

        $res->assertJsonPath('data.state', 'pending')->assertJsonPath('data.interval_seconds', 60)->assertJsonPath('data.last_check', null)
            ->assertJsonPath('data.degraded_threshold', 3)->assertJsonPath('data.latency_threshold_ms', null);
        $this->assertArrayNotHasKey('consecutive_failures', $res->json('data'));
        $m = Monitor::sole();
        $this->assertSame([$this->ws->id, 'pending', 1, 0], [$m->workspace_id, $m->current_state, $m->revision, $m->consecutive_failures]);
        $this->assertEquals($this->t0, $m->next_check_at);
    }

    public function test_validation_rejects_bad_input(): void
    {
        $this->actingAs($this->as(Role::Owner), 'sanctum');
        $ok = ['name' => 'Home', 'url' => 'https://example.com'];
        foreach ([
            ['url' => 'ftp://example.com'], ['url' => ['x']], ['name' => ['x']], ['url' => 'javascript:alert(1)'], ['url' => 'https://user:pw@example.com'], ['url' => 'https://'],
            ['url' => 'https://example.com/'.str_repeat('a', 2100)], ['method' => 'POST'], ['interval_seconds' => 10], ['timeout_ms' => 500],
            ['timeout_ms' => 60000], ['timeout_ms' => 40000, 'interval_seconds' => 30], ['status_min' => 99], ['status_min' => 500, 'status_max' => 400], ['name' => ''],
        ] as $bad) {
            $this->postJson($this->base(), $bad + $ok)->assertUnprocessable();
        }
        $this->assertSame(0, Monitor::count());
        $this->postJson($this->base(), $ok + ['method' => 'HEAD', 'interval_seconds' => 30, 'timeout_ms' => 5000, 'status_min' => 200, 'status_max' => 399])->assertCreated();
    }

    // --- read ---

    public function test_list_shows_derived_state_and_last_check_without_internals(): void
    {
        $m = $this->monitor();
        $this->report($m, 'U', 0);
        $this->actingAs($this->as(Role::Viewer), 'sanctum');

        $row = $this->getJson($this->base())->json('data.0');
        $this->assertSame(['up', 'up', 5], [$row['state'], $row['last_check']['outcome'], $row['last_check']['total_ms']]);
        $this->assertArrayNotHasKey('current_state', $row);
        $this->assertArrayNotHasKey('revision', $row);

        $this->travelTo($this->t0->addSeconds(121)); // gap over 2x the interval
        $this->assertSame('unknown', $this->getJson($this->base())->json('data.0.state'));
    }

    public function test_detail_includes_availability_and_null_uptime_without_data(): void
    {
        $m = $this->monitor();
        $this->actingAs($this->as(Role::Viewer), 'sanctum');
        $this->assertNull($this->getJson($this->base()."/$m->id")->assertOk()->json('data.availability_24h.uptime_pct'));
        $this->report($m, 'U', 0);
        $this->travelTo($this->t0->addSeconds(60));
        $this->assertSame(100.0, (float) $this->getJson($this->base()."/$m->id")->json('data.availability_24h.uptime_pct'));
    }

    public function test_checks_are_cursor_paginated_newest_first(): void
    {
        $m = $this->monitor();
        foreach (range(0, 4) as $i) {
            $this->report($m, 'U', $i * 60);
        }
        $this->actingAs($this->as(Role::Viewer), 'sanctum');

        $p1 = $this->getJson($this->base()."/$m->id/checks?limit=2")->assertOk();
        $this->assertCount(2, $p1->json('data'));
        $this->assertNull($p1->json('meta.prev_cursor'));
        $p2 = $this->getJson($this->base()."/$m->id/checks?limit=2&cursor=".$p1->json('meta.next_cursor'))->assertOk();
        $this->assertTrue($p2->json('data.0.observed_at') < $p1->json('data.1.observed_at'));
        $this->assertNotNull($p2->json('meta.prev_cursor'));
        $this->getJson($this->base()."/$m->id/checks?limit=500")->assertUnprocessable();
    }

    // --- update ---

    public function test_patch_bumps_revision_only_for_check_affecting_changes(): void
    {
        $m = $this->monitor();
        $this->actingAs($this->as(Role::Editor), 'sanctum');
        $this->report($m, 'D', 0);
        $this->assertSame(1, $m->fresh()->consecutive_failures);

        $this->patchJson($this->base()."/$m->id", ['name' => 'Renamed'])->assertOk()->assertJsonPath('data.name', 'Renamed');
        $this->assertSame([1, 1], [$m->fresh()->revision, $m->fresh()->consecutive_failures]);

        $this->patchJson($this->base()."/$m->id", ['url' => 'https://example.com'])->assertOk(); // same value
        $this->assertSame(1, $m->fresh()->revision);

        $this->patchJson($this->base()."/$m->id", ['url' => 'https://new.example.com'])->assertOk();
        $f = $m->fresh();
        $this->assertSame([2, 0, 'suspect'], [$f->revision, $f->consecutive_failures, $f->current_state], 'counters reset, state kept');
    }

    public function test_patch_interval_schedules_a_check_now_and_checks_merged_values(): void
    {
        $m = $this->monitor(['timeout_ms' => 30000, 'next_check_at' => $this->t0->addHour()]);
        $this->actingAs($this->as(Role::Admin), 'sanctum');
        $this->patchJson($this->base()."/$m->id", ['interval_seconds' => 30])->assertUnprocessable(); // stored 30s timeout no longer fits
        $this->assertSame(60, $m->fresh()->interval_seconds);
        $this->patchJson($this->base()."/$m->id", ['interval_seconds' => 300])->assertOk();
        $this->assertEquals($this->t0, $m->fresh()->next_check_at);
    }

    public function test_delete_removes_monitor_and_history(): void
    {
        $m = $this->monitor();
        $this->report($m, 'U', 0);
        $this->actingAs($this->as(Role::Editor), 'sanctum');
        $this->deleteJson($this->base()."/$m->id")->assertNoContent();
        $this->assertSame([0, 0, 0], [Monitor::count(), CheckRun::count(), MonitorCheck::count()]);
    }

    // --- pause and resume ---

    public function test_pause_stops_scheduling_drops_queued_runs_and_is_idempotent(): void
    {
        $m = $this->monitor();
        $this->report($m, 'D', 0); // queues a retry
        $this->assertSame(1, CheckRun::where('status', 'queued')->count());
        $this->actingAs($this->as(Role::Editor), 'sanctum');

        $this->postJson($this->base()."/$m->id/pause")->assertOk()->assertJsonPath('data.state', 'paused')->assertJsonPath('data.enabled', false);
        $this->postJson($this->base()."/$m->id/pause")->assertOk();
        $this->assertSame(0, CheckRun::where('status', 'queued')->count());
        $this->assertSame([], (new ProbeQueue)->lease($this->probe, 5, $this->t0->addMinutes(5)));
        $this->assertSame(1, MonitorStateEvent::where('new_state', 'paused')->count());
    }

    public function test_result_for_a_paused_monitor_is_recorded_but_changes_nothing(): void
    {
        $m = $this->monitor();
        $this->actingAs($this->as(Role::Editor), 'sanctum');
        $this->postJson($this->base()."/$m->id/pause")->assertOk();
        $this->report($m, 'U', 60);
        $this->assertSame(['paused', 1], [$m->fresh()->current_state, MonitorCheck::count()]);
    }

    public function test_resume_from_pause_while_down_keeps_one_incident_and_can_fail_or_recover(): void
    {
        $m = $this->monitor();
        foreach ([0, 60, 120] as $i => $slot) {
            $this->report($m, 'D', $slot);
        }
        $this->assertSame('down', $m->fresh()->current_state);
        $this->actingAs($this->as(Role::Editor), 'sanctum');
        $this->postJson($this->base()."/$m->id/pause")->assertOk();
        $this->postJson($this->base()."/$m->id/resume")->assertOk()->assertJsonPath('data.state', 'down')->assertJsonPath('data.enabled', true);

        foreach ([300, 360, 420] as $slot) { // would trip the unique index if open() created a second incident
            $this->report($m, 'D', $slot);
        }
        $this->assertSame(1, Incident::count());

        foreach ([480, 540] as $slot) {
            $this->report($m, 'U', $slot);
        }
        $this->assertSame(['resolved', 'up'], [Incident::sole()->status, $m->fresh()->current_state]);
    }

    public function test_threshold_with_an_unresolved_incident_already_present_reuses_it(): void
    {
        // Defense in depth: no path should leave a non-down monitor with an open incident, but a crash here would drop every result.
        $m = $this->monitor();
        Incident::create(['workspace_id' => $this->ws->id, 'monitor_id' => $m->id, 'started_at' => $this->t0]);
        foreach ([0, 60, 120] as $slot) {
            $this->report($m, 'D', $slot);
        }
        $this->assertSame([1, 'down'], [Incident::count(), $m->fresh()->current_state]);
    }

    public function test_resume_without_incident_starts_pending_and_queues_a_check(): void
    {
        $m = $this->monitor(['next_check_at' => $this->t0->addYear()]);
        $this->actingAs($this->as(Role::Editor), 'sanctum');
        $this->postJson($this->base()."/$m->id/pause");
        $this->postJson($this->base()."/$m->id/resume")->assertJsonPath('data.state', 'pending');
        $this->assertEquals($this->t0, $m->fresh()->next_check_at);
        $this->postJson($this->base()."/$m->id/resume")->assertOk(); // idempotent
    }
}
