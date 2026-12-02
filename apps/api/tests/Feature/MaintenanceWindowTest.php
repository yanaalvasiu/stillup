<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\MaintenanceWindow;
use App\Models\Monitor;
use App\Models\User;
use App\Models\Workspace;
use App\Monitoring\Availability;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MaintenanceWindowTest extends TestCase
{
    use RefreshDatabase;

    private Workspace $ws;

    private Monitor $m;

    private CarbonImmutable $now;

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = CarbonImmutable::parse('2026-03-10 12:00:00');
        $this->travelTo($this->now);
        $this->ws = Workspace::create(['name' => 'Acme']);
        $this->m = Monitor::create(['workspace_id' => $this->ws->id, 'name' => 'Site', 'url' => 'https://example.com']);
    }

    private function as(Role $role, ?Workspace $ws = null): void
    {
        $u = User::factory()->create();
        ($ws ?? $this->ws)->members()->create(['user_id' => $u->id, 'role' => $role]);
        $this->actingAs($u);
    }

    private function url(?Monitor $m = null, string $tail = ''): string
    {
        $m ??= $this->m;

        return "/api/v1/workspaces/{$m->workspace_id}/monitors/{$m->id}/maintenance-windows".$tail;
    }

    private function body(string $from = '+1 hour', string $to = '+2 hours'): array
    {
        return ['starts_at' => $this->now->modify($from)->toIso8601ZuluString(), 'ends_at' => $this->now->modify($to)->toIso8601ZuluString(), 'note' => 'DB upgrade'];
    }

    public function test_down_time_inside_maintenance_is_not_downtime_and_shrinks_the_window(): void
    {
        // Observations 0 and 60 cover 0..180. Down 100..180. Maintenance 100..300 removes all of the down time and 80s of known time.
        $r = Availability::compute([0, 60], 120, [[100, 180]], 0, 600, [[100, 300]]);
        $this->assertSame([400, 100, 0, 100.0], [$r['window_seconds'], $r['known_seconds'], $r['downtime_seconds'], $r['uptime_pct']]);
    }

    public function test_overlapping_pause_and_maintenance_are_not_subtracted_twice(): void
    {
        $r = Availability::compute([0, 60], 120, [], 0, 600, [[100, 300], [200, 400]]);
        $this->assertSame(300, $r['window_seconds']); // 100..400 excluded once
        $this->assertSame(100, $r['known_seconds']);
    }

    public function test_for_monitor_excludes_stored_windows(): void
    {
        $from = $this->now->subHour();
        MaintenanceWindow::create(['monitor_id' => $this->m->id, 'starts_at' => $from->addMinutes(10), 'ends_at' => $from->addMinutes(20)]);
        MaintenanceWindow::create(['monitor_id' => $this->m->id, 'starts_at' => $this->now->addDay(), 'ends_at' => $this->now->addDays(2)]);

        $this->assertSame(3000, Availability::forMonitor($this->m, $from, $this->now)['window_seconds']);
    }

    public function test_editor_creates_lists_and_cancels_a_future_window(): void
    {
        $this->as(Role::Editor);
        $id = $this->postJson($this->url(), $this->body())->assertCreated()->assertJsonPath('data.note', 'DB upgrade')->json('data.id');
        $this->getJson($this->url())->assertOk()->assertJsonCount(1, 'data');
        $this->deleteJson($this->url(null, "/$id"))->assertNoContent();
        $this->getJson($this->url())->assertJsonCount(0, 'data');
    }

    public function test_started_windows_cannot_be_removed_and_past_ones_cannot_be_created(): void
    {
        $this->as(Role::Owner);
        $w = MaintenanceWindow::create(['monitor_id' => $this->m->id, 'starts_at' => $this->now->subMinute(), 'ends_at' => $this->now->addHour()]);
        $this->deleteJson($this->url(null, "/{$w->id}"))->assertStatus(409);

        $this->postJson($this->url(), $this->body('-2 hours', '+1 hour'))->assertStatus(422)->assertJsonValidationErrors('starts_at');
        $res = $this->postJson($this->url(), $this->body('-30 seconds', '+1 hour'))->assertCreated();
        $this->assertSame($this->now->toIso8601ZuluString(), $res->json('data.starts_at'), 'a start inside the grace minute is stored as now');
    }

    public function test_validates_order_and_maximum_length(): void
    {
        $this->as(Role::Owner);
        $this->postJson($this->url(), $this->body('+2 hours', '+1 hour'))->assertStatus(422);
        $this->postJson($this->url(), $this->body('+1 hour', '+9 days'))->assertStatus(422)->assertJsonValidationErrors('ends_at');
        $this->postJson($this->url(), ['note' => 'x'])->assertStatus(422);
    }

    public function test_roles_and_workspace_scoping(): void
    {
        $this->as(Role::Viewer);
        $this->getJson($this->url())->assertOk();
        $this->postJson($this->url(), $this->body())->assertForbidden();

        $other = Workspace::create(['name' => 'Other']);
        $this->as(Role::Owner, $other);
        $this->getJson($this->url())->assertNotFound();
        $this->postJson($this->url(), $this->body())->assertNotFound();

        // A window reached through another monitor of the same workspace, or another workspace, is not found.
        $this->as(Role::Owner);
        $w = MaintenanceWindow::create(['monitor_id' => $this->m->id, 'starts_at' => $this->now->addHour(), 'ends_at' => $this->now->addHours(2)]);
        $second = Monitor::create(['workspace_id' => $this->ws->id, 'name' => 'Other site', 'url' => 'https://example.org']);
        $this->deleteJson($this->url($second, "/{$w->id}"))->assertNotFound();
        $this->assertSame(1, MaintenanceWindow::count());
    }

    public function test_a_running_window_can_be_ended_now_but_not_others(): void
    {
        $this->as(Role::Editor);
        $running = MaintenanceWindow::create(['monitor_id' => $this->m->id, 'starts_at' => $this->now->subMinutes(10), 'ends_at' => $this->now->addDays(2)]);
        $future = MaintenanceWindow::create(['monitor_id' => $this->m->id, 'starts_at' => $this->now->addHour(), 'ends_at' => $this->now->addHours(2)]);
        $past = MaintenanceWindow::create(['monitor_id' => $this->m->id, 'starts_at' => $this->now->subHours(2), 'ends_at' => $this->now->subHour()]);

        $this->postJson($this->url(null, "/{$running->id}/end"))->assertOk()->assertJsonPath('data.ends_at', $this->now->toIso8601ZuluString());
        $this->postJson($this->url(null, "/{$running->id}/end"))->assertStatus(409);
        $this->postJson($this->url(null, "/{$future->id}/end"))->assertStatus(409);
        $this->postJson($this->url(null, "/{$past->id}/end"))->assertStatus(409);

        $this->as(Role::Viewer);
        $this->postJson($this->url(null, "/{$future->id}/end"))->assertForbidden();
    }
}
