<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Mail\AlertMail;
use App\Models\AlertChannel;
use App\Models\AlertDelivery;
use App\Models\Incident;
use App\Models\MaintenanceWindow;
use App\Models\Monitor;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use App\Monitoring\AlertDispatcher;
use App\Monitoring\AlertOutbox;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class AlertOutboxTest extends TestCase
{
    use RefreshDatabase;

    private Workspace $ws;

    private Monitor $m;

    private CarbonImmutable $now;

    private const PUBLIC_IP = 'https://93.184.216.34/hook';

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = CarbonImmutable::parse('2026-01-01 00:00:00');
        $this->travelTo($this->now);
        $this->ws = Workspace::create(['name' => 'Acme']);
        $this->m = Monitor::create(['workspace_id' => $this->ws->id, 'name' => 'Site', 'url' => 'https://example.com']);
    }

    private function user(Role $role): User
    {
        $u = User::factory()->create();
        WorkspaceMember::create(['workspace_id' => $this->ws->id, 'user_id' => $u->id, 'role' => $role]);

        return $u;
    }

    private function incident(): Incident
    {
        return Incident::create(['workspace_id' => $this->ws->id, 'monitor_id' => $this->m->id, 'started_at' => $this->now]);
    }

    private function webhook(string $url = self::PUBLIC_IP): AlertChannel
    {
        return AlertChannel::create(['workspace_id' => $this->ws->id, 'type' => 'webhook', 'name' => 'Hook', 'config' => ['url' => $url, 'secret' => 'whsec_test']]);
    }

    public function test_enqueue_is_deduplicated_per_event_and_channel(): void
    {
        $this->webhook();
        $i = $this->incident();
        AlertOutbox::enqueue($i, 'opened', $this->m, $this->now);
        AlertOutbox::enqueue($i, 'opened', $this->m, $this->now);

        $this->assertSame(1, AlertDelivery::count());
    }

    public function test_maintenance_suppresses_enqueue(): void
    {
        $this->webhook();
        MaintenanceWindow::create(['monitor_id' => $this->m->id, 'starts_at' => $this->now->subMinute(), 'ends_at' => $this->now->addHour(), 'note' => 'deploy']);
        AlertOutbox::enqueue($this->incident(), 'opened', $this->m, $this->now);

        $this->assertSame(0, AlertDelivery::count());
    }

    public function test_ack_and_resolve_only_pair_with_an_opened_delivery(): void
    {
        $i = $this->incident();
        AlertOutbox::enqueue($i, 'resolved', $this->m, $this->now); // channel did not exist yet: no pairing
        $this->webhook();
        AlertOutbox::enqueue($i, 'resolved', $this->m, $this->now);

        $this->assertSame(0, AlertDelivery::count());
    }

    public function test_webhook_is_signed_and_marked_sent_only_after_2xx(): void
    {
        $this->webhook();
        AlertOutbox::enqueue($this->incident(), 'opened', $this->m, $this->now);
        Http::fake(['https://93.184.216.34/*' => Http::response('', 204)]);

        app(AlertDispatcher::class)->run($this->now);

        Http::assertSent(function ($req) {
            $ts = $req->header('X-Stillup-Timestamp')[0];

            return $req->hasHeader('X-Stillup-Delivery')
                && $req->header('X-Stillup-Signature')[0] === 'sha256='.hash_hmac('sha256', $ts.'.'.$req->body(), 'whsec_test');
        });
        $this->assertNotNull(AlertDelivery::first()->sent_at);
    }

    public function test_retryable_failure_backs_off_and_4xx_is_terminal(): void
    {
        $this->webhook();
        AlertOutbox::enqueue($this->incident(), 'opened', $this->m, $this->now);
        $status = 500;
        Http::fake(function () use (&$status) {
            return Http::response('', $status);
        });
        app(AlertDispatcher::class)->run($this->now);
        $row = AlertDelivery::first();
        $this->assertSame(1, $row->attempts);
        $this->assertNull($row->failed_at);
        $this->assertTrue($row->next_attempt_at->gt($this->now));

        $status = 410;
        app(AlertDispatcher::class)->run($row->next_attempt_at);
        $this->assertNotNull(AlertDelivery::first()->failed_at);
    }

    public function test_email_goes_to_every_member_and_is_sent_once(): void
    {
        Mail::fake();
        $viewer = $this->user(Role::Viewer);
        $editor = $this->user(Role::Editor);
        AlertChannel::create(['workspace_id' => $this->ws->id, 'type' => 'email', 'name' => 'Team', 'config' => []]);
        AlertOutbox::enqueue($this->incident(), 'opened', $this->m, $this->now);

        app(AlertDispatcher::class)->run($this->now);
        app(AlertDispatcher::class)->run($this->now);

        Mail::assertSent(AlertMail::class, 1);
        Mail::assertSent(AlertMail::class, fn ($m) => $m->hasTo($viewer->email) && $m->hasTo($editor->email));
        $this->assertNotNull(AlertDelivery::first()->sent_at);
    }

    public function test_owner_can_delete_a_channel_but_other_workspaces_channels_are_404(): void
    {
        $owner = $this->user(Role::Owner);
        $mine = $this->webhook();
        $other = Workspace::create(['name' => 'Other']);
        $theirs = AlertChannel::create(['workspace_id' => $other->id, 'type' => 'email', 'name' => 'x', 'config' => []]);

        $this->actingAs($owner)->deleteJson("/api/v1/workspaces/{$this->ws->id}/alert-channels/{$mine->id}")->assertNoContent();
        $this->assertNull(AlertChannel::find($mine->id));
        $this->actingAs($owner)->deleteJson("/api/v1/workspaces/{$this->ws->id}/alert-channels/{$theirs->id}")->assertNotFound();
    }

    public function test_test_endpoint_is_admin_only_and_never_echoes_the_receiver(): void
    {
        $editor = $this->user(Role::Editor);
        $owner = $this->user(Role::Owner);
        $channel = $this->webhook();
        $url = "/api/v1/workspaces/{$this->ws->id}/alert-channels/{$channel->id}/test";

        $this->actingAs($editor)->postJson($url)->assertForbidden();

        Http::fake(['https://93.184.216.34/*' => Http::response('SECRET-BODY-123', 500)]);
        $res = $this->actingAs($owner)->postJson($url)->assertStatus(422);
        $this->assertStringNotContainsString('SECRET-BODY-123', $res->getContent());
    }

    public function test_email_test_sends_a_mailable(): void
    {
        Mail::fake();
        $owner = $this->user(Role::Owner);
        $viewer = $this->user(Role::Viewer);
        $channel = AlertChannel::create(['workspace_id' => $this->ws->id, 'type' => 'email', 'name' => 'Team', 'config' => []]);

        $this->actingAs($owner)->postJson("/api/v1/workspaces/{$this->ws->id}/alert-channels/{$channel->id}/test")->assertOk();
        Mail::assertSent(AlertMail::class, fn ($m) => $m->hasTo($viewer->email));
    }

    public function test_alerts_deliver_command_is_registered_and_runs(): void
    {
        $this->artisan('alerts:deliver')->assertSuccessful();
    }

    public function test_unresolvable_host_is_a_422_not_a_500(): void
    {
        $owner = $this->user(Role::Owner);
        $this->actingAs($owner)->postJson("/api/v1/workspaces/{$this->ws->id}/alert-channels", ['type' => 'webhook', 'name' => 'x', 'url' => 'https://nonexistent.invalid/hook'])
            ->assertStatus(422);
    }

    public function test_unsafe_webhook_urls_are_rejected(): void
    {
        $owner = $this->user(Role::Owner);
        foreach (['http://93.184.216.34/hook', 'https://127.0.0.1/hook', 'https://localhost/hook', 'https://169.254.169.254/latest', 'https://[::1]/hook', 'https://[::ffff:127.0.0.1]/hook'] as $url) {
            $this->actingAs($owner)->postJson("/api/v1/workspaces/{$this->ws->id}/alert-channels", ['type' => 'webhook', 'name' => 'x', 'url' => $url])
                ->assertStatus(422);
        }
    }

    public function test_only_owner_and_admin_manage_and_secret_is_not_listed(): void
    {
        $editor = $this->user(Role::Editor);
        $admin = $this->user(Role::Admin);
        $url = "/api/v1/workspaces/{$this->ws->id}/alert-channels";

        $this->actingAs($editor)->getJson($url)->assertForbidden();
        $this->actingAs($editor)->postJson($url, ['type' => 'email', 'name' => 'x'])->assertForbidden();

        $created = $this->actingAs($admin)->postJson($url, ['type' => 'webhook', 'name' => 'Hook', 'url' => self::PUBLIC_IP])
            ->assertCreated()->assertJsonStructure(['data' => ['secret']]);
        $this->assertStringStartsWith('whsec_', $created->json('data.secret'));
        $this->actingAs($admin)->getJson($url)->assertOk()->assertJsonMissingPath('data.0.secret');
    }

    public function test_discord_and_telegram_channels_validate_deliver_and_hide_credentials(): void
    {
        $owner = $this->user(Role::Owner);
        $url = "/api/v1/workspaces/{$this->ws->id}/alert-channels";
        $hook = 'https://discord.com/api/webhooks/123456/abc_DEF-ghi';

        $this->actingAs($owner)->postJson($url, ['type' => 'discord', 'name' => 'D', 'url' => 'https://evil.example/api/webhooks/1/x'])->assertStatus(422);
        $this->actingAs($owner)->postJson($url, ['type' => 'telegram', 'name' => 'T', 'bot_token' => 'nope', 'chat_id' => '1'])->assertStatus(422);

        $d = $this->actingAs($owner)->postJson($url, ['type' => 'discord', 'name' => 'D', 'url' => $hook])->assertCreated()->assertJsonPath('data.url', null)->json('data.id');
        $t = $this->actingAs($owner)->postJson($url, ['type' => 'telegram', 'name' => 'T', 'bot_token' => '123456:ABCdef_ghijklmnopqrstuvwxyz', 'chat_id' => '-1001'])->assertCreated()->json('data.id');
        $this->assertStringNotContainsString('ABCdef', $this->actingAs($owner)->getJson($url)->getContent());

        Http::fake(['discord.com/*' => Http::sequence()->push('', 204)->push('', 404), 'api.telegram.org/*' => Http::response(['ok' => true])]);
        $this->actingAs($owner)->postJson("{$url}/{$d}/test")->assertOk();
        $this->actingAs($owner)->postJson("{$url}/{$t}/test")->assertOk();
        Http::assertSent(fn ($r) => str_contains($r->url(), 'api.telegram.org/bot123456:') && $r['chat_id'] === '-1001' && str_contains($r['text'], 'Test alert'));
        Http::assertSent(fn ($r) => $r->url() === $hook && $r['allowed_mentions'] === ['parse' => []]);

        $this->actingAs($owner)->postJson("{$url}/{$d}/test")->assertStatus(422);
    }

    public function test_connection_failure_does_not_store_the_credential_in_last_error(): void
    {
        $channel = AlertChannel::create(['workspace_id' => $this->ws->id, 'type' => 'telegram', 'name' => 'T', 'config' => ['bot_token' => '123456:SECRETtokenSECRETtoken12', 'chat_id' => '1']]);
        Http::fake(fn () => throw new \Illuminate\Http\Client\ConnectionException('cURL error 28 for https://api.telegram.org/bot123456:SECRETtokenSECRETtoken12/sendMessage'));
        $row = AlertDelivery::create(['dedupe_key' => 'k', 'incident_id' => $this->incident()->id, 'channel_id' => $channel->id, 'event' => 'opened', 'payload' => ['incident' => ['id' => 'i', 'monitor' => 'M', 'status' => 'open', 'started_at' => 'now']], 'next_attempt_at' => now()->subMinute()]);

        app(\App\Monitoring\AlertDispatcher::class)->run(\Carbon\CarbonImmutable::now());

        $err = $row->fresh()->last_error;
        $this->assertNotNull($err);
        $this->assertStringNotContainsString('SECRET', $err);
    }
}
