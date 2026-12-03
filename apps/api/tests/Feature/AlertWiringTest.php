<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\AlertChannel;
use App\Models\AlertDelivery;
use App\Models\CheckRun;
use App\Models\Incident;
use App\Models\Monitor;
use App\Models\Probe;
use App\Models\User;
use App\Models\Workspace;
use App\Monitoring\ProbeQueue;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Drives the real evaluator and controllers, so the outbox hooks are exercised end to end. */
class AlertWiringTest extends TestCase
{
    use RefreshDatabase;

    private CarbonImmutable $t0;

    private Probe $probe;

    private Monitor $m;

    private Workspace $ws;

    protected function setUp(): void
    {
        parent::setUp();
        $this->t0 = CarbonImmutable::parse('2026-01-01 00:00:00');
        $this->travelTo($this->t0);
        [$this->probe] = Probe::issue('local');
        $this->ws = Workspace::create(['name' => 'Acme']);
        $this->m = Monitor::create(['workspace_id' => $this->ws->id, 'name' => 'Site', 'url' => 'https://example.com']);
        AlertChannel::create(['workspace_id' => $this->ws->id, 'type' => 'email', 'name' => 'Team', 'config' => []]);
    }

    private function report(string $c, int $slot): void
    {
        $at = $this->t0->addSeconds($slot);
        $r = CheckRun::create(['monitor_id' => $this->m->id, 'scheduled_at' => $at, 'revision' => 1, 'deadline_at' => $at->addHour(),
            'status' => 'leased', 'probe_id' => $this->probe->id, 'attempt' => 1, 'lease_expires_at' => $at->addHour()]);
        (new ProbeQueue)->record($this->probe, ['run_id' => $r->id, 'attempt' => 1, 'outcome' => $c === 'D' ? 'down' : 'up', 'observed_at' => $at,
            'dns_ms' => 0, 'connect_ms' => 0, 'tls_ms' => 0, 'ttfb_ms' => 0, 'total_ms' => 0], $at);
    }

    public function test_opening_and_resolving_each_enqueue_exactly_once(): void
    {
        foreach (range(0, 2) as $i) {
            $this->report('D', $i * 60);
        }
        $this->assertSame(['opened'], AlertDelivery::pluck('event')->unique()->values()->all());
        $this->assertSame(1, AlertDelivery::count());

        // Further failures while already down must not open a second incident or resend.
        $this->report('D', 300);
        $this->assertSame(1, AlertDelivery::count());

        $this->report('U', 360);
        $this->report('U', 420);
        $this->assertSame(['opened', 'resolved'], AlertDelivery::orderBy('id')->pluck('event')->all());
        $this->assertSame('resolved', AlertDelivery::where('event', 'resolved')->first()->payload['incident']['status']);
    }

    public function test_open_then_ack_then_resolve_over_http_in_order(): void
    {
        $user = User::factory()->create();
        $this->ws->members()->create(['user_id' => $user->id, 'role' => Role::Editor]);
        foreach (range(0, 2) as $i) {
            $this->report('D', $i * 60);
        }
        $incident = Incident::sole();
        $base = "/api/v1/workspaces/{$this->ws->id}/incidents/{$incident->id}";

        $this->actingAs($user)->postJson("$base/acknowledge")->assertOk();
        $this->actingAs($user)->postJson("$base/resolve")->assertOk();

        $this->assertSame(['opened', 'acknowledged', 'resolved'], AlertDelivery::orderBy('id')->pluck('event')->all());
        $this->assertSame(['open', 'acknowledged', 'resolved'], AlertDelivery::orderBy('id')->get()->map(fn ($d) => $d->payload['incident']['status'])->all());
    }

    public function test_acknowledge_enqueues_and_is_paired_with_the_opening(): void
    {
        $this->report('D', 0);
        $this->report('D', 60);
        $this->report('D', 120);
        $incident = Incident::sole();

        $user = User::factory()->create();
        $this->ws->members()->create(['user_id' => $user->id, 'role' => Role::Editor]);
        $this->actingAs($user)->postJson("/api/v1/workspaces/{$this->ws->id}/incidents/{$incident->id}/acknowledge")->assertOk();

        $ack = AlertDelivery::where('event', 'acknowledged')->sole();
        $this->assertSame("{$incident->id}:acknowledged:{$ack->channel_id}", $ack->dedupe_key);
        $this->assertSame('acknowledged', $ack->payload['incident']['status']);
    }
}
