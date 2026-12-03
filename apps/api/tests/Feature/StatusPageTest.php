<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Incident;
use App\Models\MaintenanceWindow;
use App\Models\Monitor;
use App\Models\MonitorStateEvent;
use App\Models\User;
use App\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class StatusPageTest extends TestCase
{
    use RefreshDatabase;

    private Workspace $ws;

    private CarbonImmutable $now;

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = CarbonImmutable::parse('2026-03-10 12:00:00');
        $this->travelTo($this->now);
        $this->ws = Workspace::create(['name' => 'Acme']);
    }

    private function monitor(array $o = [], ?Workspace $ws = null): Monitor
    {
        $m = Monitor::create($o + ['workspace_id' => ($ws ?? $this->ws)->id, 'name' => 'Site', 'url' => 'https://secret.example.com/internal', 'published' => true]);

        return $m;
    }

    private function day(Monitor $m, string $date, int $known, int $down): void
    {
        DB::table('monitor_rollups')->insert(['monitor_id' => $m->id, 'period' => 'day', 'bucket_start' => $date, 'window_seconds' => 86400, 'known_seconds' => $known,
            'downtime_seconds' => $down, 'computed_at' => $this->now]);
    }

    private function url(?Workspace $ws = null): string
    {
        return '/api/v1/status/'.($ws ?? $this->ws)->id;
    }

    public function test_is_public_and_exposes_only_the_whitelist(): void
    {
        $this->monitor(['name' => 'Homepage']);
        $res = $this->getJson($this->url())->assertOk();

        $c = $res->json('data.components.0');
        $this->assertSame(['buckets', 'name', 'state', 'uptime_pct'], collect(array_keys($c))->sort()->values()->all());
        $this->assertSame(['start', 'status', 'uptime_pct', 'downtime_seconds'], array_keys($c['buckets'][0]));
        $this->assertStringNotContainsString('secret.example.com', $res->getContent());
    }

    public function test_active_incidents_are_a_whitelist_and_only_for_published_monitors(): void
    {
        $shown = $this->monitor(['name' => 'Homepage']);
        $hidden = $this->monitor(['name' => 'Hidden', 'published' => false]);
        $row = fn ($m, $o = []) => $o + ['workspace_id' => $m->workspace_id, 'monitor_id' => $m->id, 'started_at' => $this->now->subHour()];
        $open = \App\Models\Incident::create($row($shown));
        \App\Models\IncidentEvent::create(['incident_id' => $open->id, 'transition' => 'opened', 'comment' => 'secret note', 'occurred_at' => $this->now]);
        \App\Models\Incident::create($row($hidden));
        \App\Models\Incident::create($row($shown, ['status' => 'resolved', 'resolved_at' => $this->now]));

        $res = $this->getJson($this->url())->assertOk();
        $this->assertSame([['title' => 'Homepage outage', 'status' => 'investigating', 'started_at' => '2026-03-10T11:00:00Z']], $res->json('data.incidents'));
        $this->assertStringNotContainsString('secret note', $res->getContent());

        $open->update(['status' => 'acknowledged']);
        $this->assertSame('acknowledged', $this->getJson($this->url())->json('data.incidents.0.status'));
    }

    public function test_only_published_monitors_of_that_workspace_appear_and_empty_looks_like_missing(): void
    {
        $this->monitor(['name' => 'Shown']);
        $this->monitor(['name' => 'Hidden', 'published' => false]);
        $other = Workspace::create(['name' => 'Other']);
        $this->monitor(['name' => 'Elsewhere'], $other);

        $this->assertSame(['Shown'], collect($this->getJson($this->url())->json('data.components'))->pluck('name')->all());

        $empty = Workspace::create(['name' => 'Empty']);
        $this->getJson($this->url($empty))->assertNotFound();
        $this->getJson('/api/v1/status/01ARZ3NDEKTSV4RRFFQ69G5FAV')->assertNotFound();
    }

    public function test_ninety_days_oldest_first_with_gaps_unknown_and_correct_day_status(): void
    {
        $m = $this->monitor();
        $this->day($m, '2026-03-09', 86400, 0);      // ok
        $this->day($m, '2026-03-08', 86400, 600);    // down
        $this->day($m, '2026-03-07', 0, 0);          // no known time
        $days = collect($this->getJson($this->url())->json('data.components.0.buckets'));

        $this->assertCount(90, $days);
        $this->assertSame(['2025-12-11', '2026-03-10'], [$days->first()['start'], $days->last()['start']]);
        $by = $days->pluck('status', 'start');
        $this->assertSame(['ok', 'down', 'unknown', 'unknown'], [$by['2026-03-09'], $by['2026-03-08'], $by['2026-03-07'], $by['2026-03-10']], 'today has no checks yet');
        $this->assertSame(88, $days->where('status', 'unknown')->count());
        $this->assertSame([99.306, 600], [$days->firstWhere('start', '2026-03-08')['uptime_pct'], $days->firstWhere('start', '2026-03-08')['downtime_seconds']]);
        $this->assertSame([null, 0], [$days->firstWhere('start', '2026-03-07')['uptime_pct'], $days->firstWhere('start', '2026-03-07')['downtime_seconds']], 'no data is not 0% and not downtime');
    }

    public function test_uptime_sums_seconds_and_is_null_without_known_time(): void
    {
        $m = $this->monitor();
        $this->assertNull($this->getJson($this->url())->json('data.components.0.uptime_pct'));

        $this->day($m, '2026-03-09', 1000, 0);
        $this->day($m, '2026-03-08', 3000, 1000);
        $this->assertSame(75.0, (float) $this->getJson($this->url())->json('data.components.0.uptime_pct'), '(4000-1000)/4000, not an average of day percentages');
    }

    public function test_current_state_is_mapped_and_independent_of_todays_bar(): void
    {
        $m = $this->monitor();
        $m->forceFill(['last_observed_at' => $this->now])->save();
        $map = ['up' => 'ok', 'suspect' => 'ok', 'degraded' => 'degraded', 'down' => 'down', 'recovering' => 'down', 'pending' => 'unknown', 'paused' => 'unknown'];
        foreach ($map as $stored => $public) {
            $m->forceFill(['current_state' => $stored])->save();
            $this->assertSame($public, $this->getJson($this->url())->json('data.components.0.state'), $stored);
        }

        // Down earlier today, up now: today's cell says down, the current state says ok.
        MonitorStateEvent::create(['monitor_id' => $m->id, 'old_state' => 'up', 'new_state' => 'down', 'effective_at' => $this->now->subHours(6), 'reason' => 't']);
        MonitorStateEvent::create(['monitor_id' => $m->id, 'old_state' => 'down', 'new_state' => 'up', 'effective_at' => $this->now->subHours(5), 'reason' => 't']);
        $m->forceFill(['current_state' => 'up'])->save();
        $this->assertSame('ok', $this->getJson($this->url())->json('data.components.0.state'));
    }

    public function test_editors_can_publish_and_viewers_cannot(): void
    {
        $m = $this->monitor(['published' => false]);
        $u = fn (Role $r) => tap(User::factory()->create(), fn ($u) => $this->ws->members()->create(['user_id' => $u->id, 'role' => $r]));
        $url = "/api/v1/workspaces/{$this->ws->id}/monitors/$m->id";

        $this->actingAs($u(Role::Viewer))->patchJson($url, ['published' => true])->assertForbidden();
        $this->actingAs($u(Role::Editor))->patchJson($url, ['published' => true])->assertOk()->assertJsonPath('data.published', true);
        $this->assertSame(1, $m->fresh()->revision, 'publishing is not a check change');
        $this->actingAs($u(Role::Editor))->patchJson($url, ['published' => 'maybe'])->assertStatus(422);
    }

    private function hour(Monitor $m, string $at, int $known, int $down): void
    {
        DB::table('monitor_rollups')->insert(['monitor_id' => $m->id, 'period' => 'hour', 'bucket_start' => $at, 'window_seconds' => 3600, 'known_seconds' => $known,
            'downtime_seconds' => $down, 'computed_at' => $this->now]);
    }

    public function test_hourly_and_daily_ranges_have_the_right_bucket_counts_and_default_is_90_days(): void
    {
        $m = $this->monitor();
        $this->hour($m, '2026-03-10 09:00:00', 3600, 360);
        $count = fn (string $q) => count($this->getJson($this->url().$q)->assertOk()->json('data.components.0.buckets'));

        $this->assertSame([24, 168, 30, 90, 90], [$count('?range=24h'), $count('?range=7d'), $count('?range=30d'), $count('?range=90d'), $count('')]);

        $b = collect($this->getJson($this->url().'?range=24h')->json('data.components.0.buckets'));
        $this->assertSame(['2026-03-09T13:00:00Z', '2026-03-10T12:00:00Z'], [$b->first()['start'], $b->last()['start']]);
        $this->assertSame([90, 360], [$b->firstWhere('start', '2026-03-10T09:00:00Z')['uptime_pct'], $b->firstWhere('start', '2026-03-10T09:00:00Z')['downtime_seconds']]);
        $this->assertSame('24h', $this->getJson($this->url().'?range=24h')->json('data.range'));
    }

    public function test_last_checked_at_is_null_until_a_monitor_is_observed_then_its_latest_time(): void
    {
        $m = $this->monitor();
        $this->assertNull($this->getJson($this->url())->assertOk()->json('data.last_checked_at'));

        $m->forceFill(['last_observed_at' => $this->now->subMinutes(2)])->save();
        $this->assertSame($this->now->subMinutes(2)->utc()->toIso8601ZuluString(), $this->getJson($this->url())->json('data.last_checked_at'));
    }

    public function test_unknown_range_is_rejected(): void
    {
        $this->monitor();
        $this->getJson($this->url().'?range=1y')->assertStatus(422)->assertJsonValidationErrors('range');
    }

    public function test_history_lists_recent_resolved_outages_only_for_published_monitors(): void
    {
        $shown = $this->monitor(['name' => 'Homepage']);
        $hidden = $this->monitor(['name' => 'Hidden', 'published' => false]);
        $row = fn ($m, $o = []) => $o + ['workspace_id' => $m->workspace_id, 'monitor_id' => $m->id, 'status' => 'resolved'];
        \App\Models\Incident::create($row($shown, ['started_at' => $this->now->subDays(2), 'resolved_at' => $this->now->subDays(2)->addMinutes(30)]));
        \App\Models\Incident::create($row($shown, ['started_at' => $this->now->subDays(100), 'resolved_at' => $this->now->subDays(100)->addHour()]));
        \App\Models\Incident::create($row($hidden, ['started_at' => $this->now->subDay(), 'resolved_at' => $this->now]));
        \App\Models\Incident::create($row($shown, ['status' => 'open', 'started_at' => $this->now->subHour()]));

        $res = $this->getJson($this->url())->assertOk();
        $this->assertSame([['title' => 'Homepage outage', 'started_at' => '2026-03-08T12:00:00Z', 'resolved_at' => '2026-03-08T12:30:00Z']], $res->json('data.history'));
        $this->assertCount(1, $res->json('data.incidents'));
    }

    public function test_maintenance_shows_as_state_and_bucket_status(): void
    {
        $m = $this->monitor();
        MaintenanceWindow::create(['monitor_id' => $m->id, 'starts_at' => $this->now->subDays(2)->startOfDay(), 'ends_at' => $this->now->addHour()]);

        $c = $this->getJson($this->url())->assertOk()->json('data.components.0');
        $this->assertSame('maintenance', $c['state']);
        $this->assertSame('maintenance', $c['buckets'][array_key_last($c['buckets']) - 1]['status']);
        $this->assertSame('unknown', $c['buckets'][0]['status']);
    }

    public function test_latency_is_hidden_unless_the_monitor_opts_in(): void
    {
        $m = $this->monitor();
        $date = $this->now->subDay()->toDateString();
        DB::table('monitor_rollups')->insert(['monitor_id' => $m->id, 'period' => 'day', 'bucket_start' => $date, 'window_seconds' => 86400, 'known_seconds' => 86400,
            'downtime_seconds' => 0, 'checks_up' => 4, 'latency_sum_ms' => 1002, 'latency_max_ms' => 900, 'computed_at' => $this->now]);
        $yesterday = fn () => collect($this->getJson($this->url())->assertOk()->json('data.components.0.buckets'))->firstWhere('start', $date);

        $off = $yesterday();
        $this->assertArrayNotHasKey('latency_ms', $off);
        $this->assertStringNotContainsString('1002', json_encode($this->getJson($this->url())->json()));

        $m->update(['show_latency' => true]);
        $on = $yesterday();
        $this->assertSame(251, $on['latency_ms']); // 1002 / 4, rounded
        $this->assertArrayNotHasKey('latency_max_ms', $on);
    }

    public function test_feed_lists_public_incidents_only(): void
    {
        $m = $this->monitor(['name' => 'Site <b>']);
        $hidden = $this->monitor(['name' => 'Private', 'published' => false]);
        Incident::create(['workspace_id' => $this->ws->id, 'monitor_id' => $m->id, 'started_at' => $this->now->subHour()]);
        Incident::create(['workspace_id' => $this->ws->id, 'monitor_id' => $hidden->id, 'started_at' => $this->now->subHour()]);
        Incident::create(['workspace_id' => $this->ws->id, 'monitor_id' => $m->id, 'status' => 'resolved', 'started_at' => $this->now->subDays(2), 'resolved_at' => $this->now->subDay()]);

        $r = $this->get($this->url().'/feed')->assertOk();
        $this->assertStringStartsWith('application/atom+xml', $r->headers->get('Content-Type'));
        $xml = simplexml_load_string($r->getContent());
        $this->assertNotFalse($xml);
        $titles = [];
        foreach ($xml->entry as $e) {
            $titles[] = (string) $e->title;
        }
        $this->assertSame(['Investigating: Site <b> outage', 'Resolved: Site <b> outage'], $titles);
        $body = $r->getContent();
        $this->assertStringNotContainsString('Private', $body);
        $this->assertStringNotContainsString('secret.example.com', $body);
        $this->assertStringNotContainsString($m->id, $body);
    }

    public function test_feed_is_404_with_nothing_published(): void
    {
        $this->monitor(['published' => false]);
        $this->get($this->url().'/feed')->assertNotFound();
    }
}
