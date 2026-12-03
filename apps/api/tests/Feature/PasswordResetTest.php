<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    public function test_forgot_password_sends_spa_link_and_does_not_reveal_accounts(): void
    {
        Notification::fake();
        $user = User::factory()->create();

        $known = $this->postJson('/api/v1/auth/forgot-password', ['email' => $user->email])->assertStatus(202);
        $unknown = $this->postJson('/api/v1/auth/forgot-password', ['email' => 'nobody@example.com'])->assertStatus(202);

        $this->assertSame($known->json(), $unknown->json());
        Notification::assertSentToTimes($user, ResetPassword::class, 1);
        Notification::assertCount(1);
        Notification::assertSentTo($user, ResetPassword::class, function ($n) use ($user) {
            $url = $n->toMail($user)->actionUrl;
            $this->assertStringStartsWith(config('app.frontend_url').'/reset-password#token=', $url);

            return true;
        });
    }

    public function test_reset_sets_password_and_revokes_tokens(): void
    {
        $user = User::factory()->create();
        $user->createToken('old');
        $token = Password::createToken($user);

        $this->postJson('/api/v1/auth/reset-password', [
            'token' => $token, 'email' => $user->email,
            'password' => 'brand-new-password-1', 'password_confirmation' => 'brand-new-password-1',
        ])->assertOk();

        $this->assertSame(0, $user->tokens()->count());
        $this->assertTrue(\Hash::check('brand-new-password-1', $user->fresh()->password));
        // Token is single-use.
        $this->postJson('/api/v1/auth/reset-password', [
            'token' => $token, 'email' => $user->email,
            'password' => 'another-password-22', 'password_confirmation' => 'another-password-22',
        ])->assertUnprocessable();
    }

    public function test_reset_rejects_bad_token_and_weak_password(): void
    {
        $user = User::factory()->create();
        $good = Password::createToken($user);

        $this->postJson('/api/v1/auth/reset-password', [
            'token' => 'bad', 'email' => $user->email,
            'password' => 'brand-new-password-1', 'password_confirmation' => 'brand-new-password-1',
        ])->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->postJson('/api/v1/auth/reset-password', [
            'token' => $good, 'email' => $user->email, 'password' => 'short', 'password_confirmation' => 'short',
        ])->assertUnprocessable()->assertJsonValidationErrors('password');
    }

    public function test_reset_ends_existing_browser_sessions(): void
    {
        $user = User::factory()->create(['password' => 'old-password-long-1']);
        $token = Password::createToken($user);

        $this->withHeader('Origin', 'http://localhost')->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'old-password-long-1'])->assertOk();
        $this->withHeader('Origin', 'http://localhost')->getJson('/api/v1/user')->assertOk();

        $this->postJson('/api/v1/auth/reset-password', [
            'token' => $token, 'email' => $user->email,
            'password' => 'brand-new-password-1', 'password_confirmation' => 'brand-new-password-1',
        ])->assertOk();
        $this->app['auth']->forgetGuards();

        $this->withHeader('Origin', 'http://localhost')->getJson('/api/v1/user')->assertUnauthorized();
    }

    public function test_database_connection_is_read_committed(): void
    {
        $this->assertSame('READ-COMMITTED', \DB::selectOne('select @@transaction_isolation as i')->i);
    }

    public function test_database_connection_is_utc(): void
    {
        $this->assertSame('+00:00', \DB::selectOne('select @@session.time_zone as tz')->tz);
    }
}
