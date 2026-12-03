<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Incident;
use App\Models\IncidentEvent;
use App\Models\Monitor;
use App\Models\MonitorStateEvent;
use App\Models\User;
use App\Models\Workspace;
use App\Monitoring\Availability;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class IncidentTest extends TestCase
{
    use RefreshDatabase;

    private Workspace $ws;

    private Monitor $m;

    private CarbonImmutable $t0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->t0 = CarbonImmutable::parse('2026-01-01 00:00:00');
        $this->travelTo($this->t0->addHour());
        $this->ws = Workspace::create(['name' => 'Acme']);
        $this->m = $this->monitor($this->ws);
    }

    private function monitor(Workspace $ws): Monitor
    {
        return Monitor::create(['workspace_id' => $ws->id, 'name' => 'Site', 'url' => 'https://example.com']);
    }

    private function incident(Monitor $m, array $o = []): Incident
    {
        return Incident::create($o + ['workspace_id' => $m->workspace_id, 'monitor_id' => $m->id, 'started_at' => $this->t0]);
    }

    private function as(Role $role, ?Workspace $ws = null): User
    {
        $u = User::factory()->create();
        ($ws ?? $this->ws)->members()->create(['user_id' => $u->id, 'role' => $role]);

        return $u;
    }

    private function url(string $path = '', ?Workspace $ws = null): string
    {
        return '/api/v1/workspaces/'.($ws ?? $this->ws)->id.'/incidents'.$path;
    }

    public function test_list_is_newest_first_filterable_and_paginated(): void
    {
        $old = $this->incident($this->m, ['started_at' => $this->t0, 'status' => 'resolved']);
        $new = $this->incident($this->m, ['started_at' => $this->t0->addMinute()]);
        $other = $this->incident($this->monitor($this->ws), ['started_at' => $this->t0->addMinutes(2)]);
        $u = $this->as(Role::Viewer);

        $ids = fn ($r) => collect($r->json('data'))->pluck('id')->all();
        $this->assertSame([$other->id, $new->id, $old->id], $ids($this->actingAs($u)->getJson($this->url())));
        $this->assertSame([$old->id], $ids($this->actingAs($u)->getJson($this->url('?status=resolved'))));
        $this->assertSame([$other->id], $ids($this->actingAs($u)->getJson($this->url('?monitor_id='.$other->monitor_id))));

        $page = $this->actingAs($u)->getJson($this->url('?limit=2'));
        $this->assertSame([$other->id, $new->id], $ids($page));
        $this->assertSame([$old->id], $ids($this->actingAs($u)->getJson($this->url('?limit=2&cursor='.$page->json('meta.next_cursor')))));
        $this->actingAs($u)->getJson($this->url('?status=bogus'))->assertStatus(422);
    }

    public function test_non_members_and_other_workspaces_get_404(): void
    {
        $i = $this->incident($this->m);
        $this->actingAs(User::factory()->create())->getJson($this->url())->assertNotFound();

        $other = Workspace::create(['name' => 'Other']);
        $member = $this->as(Role::Owner, $other);
        // Incident of workspace A addressed through workspace B's URL.
        $this->actingAs($member)->postJson($this->url("/$i->id/resolve", $other))->assertNotFound();
        $this->assertSame('open', $i->fresh()->status);
    }

    public function test_show_returns_timeline_in_order_with_actors(): void
    {
        $i = $this->incident($this->m);
        IncidentEvent::create(['incident_id' => $i->id, 'transition' => 'opened', 'occurred_at' => $this->t0]);
        $u = $this->as(Role::Editor);
        $this->actingAs($u)->postJson($this->url("/$i->id/acknowledge"), ['comment' => 'looking'])->assertOk();

        $v = $this->as(Role::Viewer);
        $res = $this->actingAs($v)->getJson($this->url("/$i->id"))->assertOk()
            ->assertJsonPath('data.status', 'acknowledged')
            ->assertJsonPath('data.events.0.transition', 'opened')
            ->assertJsonPath('data.events.0.actor', null)
            ->assertJsonPath('data.events.1.transition', 'acknowledged')
            ->assertJsonPath('data.events.1.comment', 'looking')
            ->assertJsonPath('data.events.1.actor.id', $u->id);
        $this->assertCount(2, $res->json('data.events'));
    }

    public function test_show_hides_non_members_and_other_workspaces(): void
    {
        $i = $this->incident($this->m);
        $this->actingAs(User::factory()->create())->getJson($this->url("/$i->id"))->assertNotFound();

        $other = Workspace::create(['name' => 'Other']);
        $this->actingAs($this->as(Role::Owner, $other))->getJson($this->url("/$i->id", $other))->assertNotFound();
    }

    public function test_viewers_can_read_but_not_change(): void
    {
        $i = $this->incident($this->m);
        $v = $this->as(Role::Viewer);
        $this->actingAs($v)->getJson($this->url())->assertOk();
        $this->actingAs($v)->postJson($this->url("/$i->id/acknowledge"))->assertForbidden();
        $this->actingAs($v)->postJson($this->url("/$i->id/resolve"))->assertForbidden();
    }

    public function test_acknowledge_then_resolve_record_actor_and_events(): void
    {
        $i = $this->incident($this->m);
        $u = $this->as(Role::Editor);

        $this->actingAs($u)->postJson($this->url("/$i->id/acknowledge"), ['comment' => 'looking'])
            ->assertOk()->assertJsonPath('data.status', 'acknowledged')->assertJsonPath('data.acknowledged_by', $u->id);
        $this->actingAs($u)->postJson($this->url("/$i->id/acknowledge"))->assertStatus(409);

        $this->actingAs($u)->postJson($this->url("/$i->id/resolve"))->assertOk()->assertJsonPath('data.status', 'resolved');
        $this->actingAs($u)->postJson($this->url("/$i->id/resolve"))->assertStatus(409);
        $this->actingAs($u)->postJson($this->url("/$i->id/acknowledge"))->assertStatus(409);

        $this->assertSame(['acknowledged', 'resolved'], IncidentEvent::where('incident_id', $i->id)->orderBy('id')->pluck('transition')->all());
        $this->assertSame('looking', IncidentEvent::where('transition', 'acknowledged')->first()->comment);
    }

    public function test_manual_resolve_keeps_recorded_downtime_and_the_monitor_down(): void
    {
        MonitorStateEvent::create(['monitor_id' => $this->m->id, 'old_state' => 'up', 'new_state' => 'down', 'effective_at' => $this->t0, 'reason' => 't']);
        $this->m->forceFill(['current_state' => 'down'])->save();
        $i = $this->incident($this->m);
        $from = $this->t0;
        $to = $this->t0->addMinutes(30);
        $before = Availability::forMonitor($this->m->fresh(), $from, $to);

        $this->actingAs($this->as(Role::Admin))->postJson($this->url("/$i->id/resolve"))->assertOk();

        $this->assertSame($before, Availability::forMonitor($this->m->fresh(), $from, $to));
        $this->assertSame('down', $this->m->fresh()->current_state);
        $this->assertSame(1, MonitorStateEvent::count());
    }
}
