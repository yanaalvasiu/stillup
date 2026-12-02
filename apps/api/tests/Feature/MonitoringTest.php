<?php

namespace Tests\Feature;

use App\Models\CheckRun;
use App\Models\Monitor;
use App\Models\MonitorCheck;
use App\Models\Probe;
use App\Models\User;
use App\Models\Workspace;
use App\Monitoring\ProbeQueue;
use App\Monitoring\Scheduler;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MonitoringTest extends TestCase
{
    use RefreshDatabase;

    private CarbonImmutable $now;

    private Probe $probe;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = CarbonImmutable::parse('2026-01-01 00:10:00');
        $this->travelTo($this->now); // controllers read the real clock
        [$this->probe, $this->token] = Probe::issue('local');
    }

    private function monitor(array $o = []): Monitor
    {
        return Monitor::create($o + [
            'workspace_id' => Workspace::create(['name' => 'Acme'])->id, 'name' => 'Site', 'url' => 'https://example.com',
            'interval_seconds' => 60, 'next_check_at' => $this->now,
        ]);
    }

    private function run1(?Monitor $m = null): CheckRun
    {
        $m ??= $this->monitor();
        (new Scheduler)->dispatchDue($this->now);

        return CheckRun::where('monitor_id', $m->id)->firstOrFail();
    }

    private function payload(array $job, array $o = []): array
    {
        return $o + ['run_id' => $job['run_id'], 'attempt' => $job['attempt'], 'outcome' => 'up', 'status_code' => 200,
            'observed_at' => $this->now->toIso8601ZuluString(), 'dns_ms' => 1, 'connect_ms' => 2, 'tls_ms' => 3, 'ttfb_ms' => 4, 'total_ms' => 5];
    }

    private function bearer(?string $t = null): array
    {
        return ['Authorization' => 'Bearer '.($t ?? $this->token)];
    }

    // --- scheduler ---

    public function test_due_enabled_monitors_get_one_run_and_next_slot(): void
    {
        $due = $this->monitor();
        $this->monitor(['next_check_at' => $this->now->addSecond()]);
        $this->monitor(['enabled' => false]);

        $this->assertSame(1, (new Scheduler)->dispatchDue($this->now));
        $this->assertSame(1, CheckRun::count());
        $this->assertEquals($this->now->addMinute(), $due->fresh()->next_check_at);
        $this->assertSame(0, (new Scheduler)->dispatchDue($this->now), 'rerun in the same second must not queue again');
    }

    public function test_ten_missed_intervals_queue_one_run_for_the_latest_slot(): void
    {
        $m = $this->monitor(['next_check_at' => $this->now->subMinutes(10)->subSeconds(5)]);
        (new Scheduler)->dispatchDue($this->now);

        $this->assertSame(1, CheckRun::count());
        $this->assertEquals($this->now->subSeconds(5), CheckRun::first()->scheduled_at);
        $this->assertTrue($m->fresh()->next_check_at > $this->now);
    }

    public function test_overdue_run_expires_only_without_a_live_lease(): void
    {
        $queued = $this->run1();
        $this->assertSame(1, (new Scheduler)->expireOverdue($this->now->addHour()));
        $this->assertSame('expired', $queued->fresh()->status);

        // Deadline is now+50s. Lease it at now+40s so the lease (to now+65s) outlives the deadline.
        $leased = $this->run1($this->monitor(['name' => 'B']));
        $job = (new ProbeQueue)->lease($this->probe, 10, $this->now->addSeconds(40))[0];
        $at = $this->now->addSeconds(55);
        $this->assertTrue($at > $leased->deadline_at && $at < $leased->fresh()->lease_expires_at);

        $this->assertSame(0, (new Scheduler)->expireOverdue($at));
        $this->assertSame('leased', $leased->fresh()->status);
        $this->assertSame('recorded', (new ProbeQueue)->record($this->probe, $this->payload($job), $at));
    }

    public function test_claims_use_skip_locked(): void
    {
        $this->monitor();
        $sql = [];
        DB::listen(function ($q) use (&$sql) {
            $sql[] = $q->sql;
        });
        (new Scheduler)->dispatchDue($this->now);
        (new ProbeQueue)->lease($this->probe, 1, $this->now);

        $this->assertCount(2, array_filter($sql, fn ($q) => str_contains($q, 'for update skip locked')));
    }

    // --- auth ---

    public function test_probe_endpoints_require_a_probe_token(): void
    {
        $this->getJson('/api/v1/probes/jobs')->assertUnauthorized();
        $this->getJson('/api/v1/probes/jobs', $this->bearer('stp_nope'))->assertUnauthorized();
        $this->postJson('/api/v1/probes/results', [])->assertUnauthorized();

        $sanctum = User::factory()->create()->createToken('t')->plainTextToken;
        $this->getJson('/api/v1/probes/jobs', $this->bearer($sanctum))->assertUnauthorized();
        $this->postJson('/api/v1/probes/results', [], $this->bearer($sanctum))->assertUnauthorized();
    }

    public function test_probe_token_does_not_open_user_routes_and_only_its_hash_is_stored(): void
    {
        $this->getJson('/api/v1/user', $this->bearer())->assertUnauthorized();
        $this->assertSame(hash('sha256', $this->token), $this->probe->token_hash);
        $this->assertStringNotContainsString($this->token, json_encode($this->probe->getAttributes()));
    }

    // --- lease ---

    public function test_lease_returns_job_contract_and_respects_max(): void
    {
        foreach (['A', 'B', 'C'] as $n) {
            $this->monitor(['name' => $n]);
        }
        (new Scheduler)->dispatchDue($this->now);

        $res = $this->getJson('/api/v1/probes/jobs?max=2&wait=0', $this->bearer())->assertOk()->assertJsonCount(2, 'data');
        $res->assertJsonStructure(['data' => [['run_id', 'attempt', 'url', 'method', 'timeout_ms', 'status_min', 'status_max', 'lease_expires_at']]]);
        $this->assertSame(1, $res->json('data.0.attempt'));
        $this->getJson('/api/v1/probes/jobs?max=5&wait=0', $this->bearer())->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/probes/jobs?max=101', $this->bearer())->assertUnprocessable();
        $this->assertNotNull($this->probe->fresh()->last_seen_at);
    }

    public function test_expired_lease_is_released_again_with_next_attempt_and_old_result_is_rejected(): void
    {
        $run = $this->run1();
        $q = new ProbeQueue;
        $first = $q->lease($this->probe, 1, $this->now)[0];
        $this->assertSame([], $q->lease($this->probe, 1, $this->now->addSecond()), 'live lease is not handed out twice');

        $later = $this->now->addSeconds(30); // lease (25s) over, deadline (50s) not
        $this->assertTrue($later < $run->fresh()->deadline_at);
        $second = $q->lease($this->probe, 1, $later)[0];
        $this->assertSame(2, $second['attempt']);

        $this->assertSame('conflict', $q->record($this->probe, $this->payload($first), $later));
        $this->assertSame('recorded', $q->record($this->probe, $this->payload($second), $later));
    }

    public function test_run_past_deadline_is_never_leased_and_has_no_check_row(): void
    {
        $run = $this->run1();
        $late = $run->deadline_at->addSecond();
        $this->assertSame([], (new ProbeQueue)->lease($this->probe, 5, $late));
        (new Scheduler)->expireOverdue($late);
        $this->assertSame('expired', $run->fresh()->status);
        $this->assertSame(0, MonitorCheck::count());
    }

    // --- results ---

    public function test_result_is_recorded_once(): void
    {
        $this->run1();
        $job = $this->getJson('/api/v1/probes/jobs?wait=0', $this->bearer())->json('data.0');

        $this->postJson('/api/v1/probes/results', $this->payload($job), $this->bearer())->assertNoContent();
        $check = MonitorCheck::sole();
        $this->assertSame([$job['run_id'], $this->probe->id, 'up'], [$check->check_run_id, $check->probe_id, $check->outcome]);
        $this->assertSame('completed', CheckRun::sole()->status);

        $this->postJson('/api/v1/probes/results', $this->payload($job), $this->bearer())->assertStatus(409);
        $this->assertSame(1, MonitorCheck::count());
    }

    public function test_another_probe_cannot_post_a_run_it_does_not_hold(): void
    {
        $this->run1();
        $job = $this->getJson('/api/v1/probes/jobs?wait=0', $this->bearer())->json('data.0');
        [, $otherToken] = Probe::issue('other');

        $this->postJson('/api/v1/probes/results', $this->payload($job), $this->bearer($otherToken))->assertNotFound();
        $this->postJson('/api/v1/probes/results', $this->payload($job, ['run_id' => str_repeat('0', 26)]), $this->bearer())->assertNotFound();
        $this->assertSame(0, MonitorCheck::count());
    }

    public function test_expired_lease_result_is_rejected(): void
    {
        $this->run1();
        $q = new ProbeQueue;
        $job = $q->lease($this->probe, 1, $this->now)[0];
        $this->assertSame('conflict', $q->record($this->probe, $this->payload($job), $this->now->addHour()));
        $this->assertSame(0, MonitorCheck::count());
    }

    public function test_result_validation(): void
    {
        $this->run1();
        $job = $this->getJson('/api/v1/probes/jobs?wait=0', $this->bearer())->json('data.0');
        foreach ([['outcome' => 'maybe'], ['error_class' => 'boom'], ['total_ms' => -1], ['attempt' => 0], ['status_code' => 99]] as $bad) {
            $this->postJson('/api/v1/probes/results', $this->payload($job, $bad), $this->bearer())->assertUnprocessable();
        }
        $this->postJson('/api/v1/probes/results', $this->payload($job, ['outcome' => 'unknown', 'error_class' => 'blocked', 'status_code' => null]), $this->bearer())->assertNoContent();
    }

    public function test_create_command_prints_token_once_and_stores_hash(): void
    {
        $this->artisan('probes:create', ['name' => 'edge'])->expectsOutputToContain('stp_')->assertSuccessful();
        $this->assertSame(2, Probe::count());
    }
}
