<?php

namespace Tests\Feature;

use App\Models\Incident;
use App\Models\Monitor;
use App\Models\StatusSubscriber;
use App\Models\Workspace;
use App\Monitoring\StatusNotifier;
use App\Notifications\StatusConfirmNotification;
use App\Notifications\StatusIncidentNotification;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class StatusSubscriptionTest extends TestCase
{
    use RefreshDatabase;

    private Workspace $ws;

    private Monitor $m;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->ws = Workspace::create(['name' => 'Acme']);
        $this->m = Monitor::create(['workspace_id' => $this->ws->id, 'name' => 'Site', 'url' => 'https://example.com', 'published' => true]);
    }

    private function subscribe(string $email = 'Ann@Example.com'): \Illuminate\Testing\TestResponse
    {
        return $this->postJson("/api/v1/status/{$this->ws->id}/subscribers", ['email' => $email]);
    }

    private function incident(string $condition = 'down'): Incident
    {
        return Incident::create(['workspace_id' => $this->ws->id, 'monitor_id' => $this->m->id, 'started_at' => CarbonImmutable::now(), 'condition' => $condition]);
    }

    public function test_subscribe_sends_confirmation_and_never_reveals_existing(): void
    {
        $this->subscribe()->assertStatus(202)->assertExactJson(['data' => ['status' => 'check your email']]);
        $s = StatusSubscriber::firstOrFail();
        $this->assertSame('ann@example.com', $s->email);
        $this->assertNull($s->confirmed_at);
        Notification::assertSentOnDemandTimes(StatusConfirmNotification::class, 1);

        $this->postJson('/api/v1/status-subscriptions/confirm', ['token' => $s->token('confirm')])->assertOk();
        $before = $this->subscribe('ann@example.com')->assertStatus(202)->content();
        $this->assertSame($this->subscribe('new@example.com')->content(), $before);
        Notification::assertSentOnDemandTimes(StatusConfirmNotification::class, 2); // none for the confirmed address
        $this->assertSame(2, StatusSubscriber::count());
    }

    public function test_confirmation_resend_waits_for_the_cooldown(): void
    {
        $this->subscribe()->assertStatus(202);
        $this->subscribe()->assertStatus(202);
        Notification::assertSentOnDemandTimes(StatusConfirmNotification::class, 1);

        $this->travel(16)->minutes();
        $this->subscribe()->assertStatus(202);
        Notification::assertSentOnDemandTimes(StatusConfirmNotification::class, 2);
    }

    public function test_tokens_are_purpose_bound_and_unforgeable(): void
    {
        $this->subscribe();
        $s = StatusSubscriber::firstOrFail();

        $this->postJson('/api/v1/status-subscriptions/confirm', ['token' => $s->token('unsubscribe')])->assertUnprocessable();
        $this->postJson('/api/v1/status-subscriptions/confirm', ['token' => $s->id.'.bad'])->assertUnprocessable();
        $this->postJson('/api/v1/status-subscriptions/unsubscribe', ['token' => $s->token('confirm')])->assertUnprocessable();
        $this->assertNull($s->fresh()->confirmed_at);

        $this->postJson('/api/v1/status-subscriptions/unsubscribe', ['token' => $s->token('unsubscribe')])->assertOk();
        $this->postJson('/api/v1/status-subscriptions/unsubscribe', ['token' => $s->token('unsubscribe')])->assertUnprocessable(); // gone
        $this->assertSame(0, StatusSubscriber::count());
    }

    public function test_requires_a_public_page_and_a_valid_email(): void
    {
        $this->subscribe('nope')->assertUnprocessable();
        $this->m->update(['published' => false]);
        $this->subscribe()->assertNotFound();
        $this->assertSame(0, StatusSubscriber::count());
    }

    public function test_subscribe_is_rate_limited(): void
    {
        foreach (range(1, 5) as $i) {
            $this->subscribe("u$i@example.com")->assertStatus(202);
        }
        $this->subscribe('u6@example.com')->assertStatus(429);
    }

    public function test_only_confirmed_subscribers_hear_about_published_down_incidents(): void
    {
        StatusSubscriber::create(['workspace_id' => $this->ws->id, 'email' => 'yes@example.com', 'confirmed_at' => now()]);
        StatusSubscriber::create(['workspace_id' => $this->ws->id, 'email' => 'pending@example.com']);
        $other = Workspace::create(['name' => 'Other']);
        StatusSubscriber::create(['workspace_id' => $other->id, 'email' => 'elsewhere@example.com', 'confirmed_at' => now()]);

        StatusNotifier::incident($this->incident(), false);
        Notification::assertSentOnDemandTimes(StatusIncidentNotification::class, 1);
        Notification::assertSentOnDemand(StatusIncidentNotification::class, fn ($n, $channels, $notifiable) => $notifiable->routes['mail'] === 'yes@example.com'
            && $n->title === 'Site outage' && ! $n->resolved);

        StatusNotifier::incident(Incident::first()->fresh(), true);
        Notification::assertSentOnDemandTimes(StatusIncidentNotification::class, 2);

        $this->m->update(['published' => false]);
        StatusNotifier::incident(Incident::first(), false);
        Notification::assertSentOnDemandTimes(StatusIncidentNotification::class, 2);
    }
}
