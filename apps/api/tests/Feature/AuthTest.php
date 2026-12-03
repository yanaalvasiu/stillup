<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    private array $setup = [
        'name' => 'Ada', 'email' => 'ada@example.com', 'password' => 'correct-horse-battery',
        'password_confirmation' => 'correct-horse-battery', 'workspace_name' => 'Acme',
    ];

    private function spa(): static
    {
        return $this->withHeader('Origin', 'http://localhost');
    }

    public function test_setup_creates_owner_signs_in_then_locks(): void
    {
        $this->getJson('/api/v1/setup')->assertExactJson(['data' => ['installed' => false]]);

        $this->spa()->postJson('/api/v1/setup', $this->setup)
            ->assertCreated()->assertJsonPath('data.workspaces.0.role', 'owner');
        $this->spa()->getJson('/api/v1/user')->assertOk()->assertJsonPath('data.email', 'ada@example.com');

        $this->getJson('/api/v1/setup')->assertExactJson(['data' => ['installed' => true]]);
        $this->postJson('/api/v1/setup', ['email' => 'evil@example.com'] + $this->setup)->assertStatus(409);
        $this->assertSame(1, User::count());
    }

    public function test_setup_stores_timezone_and_rejects_unknown(): void
    {
        $this->spa()->postJson('/api/v1/setup', ['timezone' => 'Mars/Base'] + $this->setup)
            ->assertUnprocessable()->assertJsonValidationErrors('timezone');
        $this->spa()->postJson('/api/v1/setup', ['timezone' => 'Europe/Berlin'] + $this->setup)
            ->assertCreated()->assertJsonPath('data.workspaces.0.timezone', 'Europe/Berlin');
    }

    public function test_setup_timezone_defaults_to_utc(): void
    {
        $this->spa()->postJson('/api/v1/setup', $this->setup)
            ->assertCreated()->assertJsonPath('data.workspaces.0.timezone', 'UTC');
    }

    public function test_setup_validates_password(): void
    {
        $this->spa()->postJson('/api/v1/setup', ['password' => 'short', 'password_confirmation' => 'short'] + $this->setup)
            ->assertUnprocessable()->assertJsonValidationErrors('password');
        $this->assertSame(0, User::count());
    }

    public function test_login_logout_and_bad_password(): void
    {
        User::factory()->create(['email' => 'a@example.com', 'password' => 'correct-horse-battery']);

        $this->spa()->postJson('/api/v1/auth/login', ['email' => 'a@example.com', 'password' => 'nope'])
            ->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->spa()->postJson('/api/v1/auth/login', ['email' => 'a@example.com', 'password' => 'correct-horse-battery'])
            ->assertOk();
        $this->spa()->getJson('/api/v1/user')->assertOk();
        $this->spa()->postJson('/api/v1/auth/logout')->assertNoContent();
        $this->app['auth']->forgetGuards(); // test app reuses one guard instance across requests
        $this->spa()->getJson('/api/v1/user')->assertUnauthorized();
    }

    public function test_setup_and_login_without_stateful_origin_fail_before_writing(): void
    {
        $this->postJson('/api/v1/setup', $this->setup)->assertStatus(400);
        $this->assertSame(0, User::count());

        User::factory()->create(['email' => 'a@example.com', 'password' => 'correct-horse-battery']);
        $this->postJson('/api/v1/auth/login', ['email' => 'a@example.com', 'password' => 'correct-horse-battery'])->assertStatus(400);
    }

    public function test_logout_with_bearer_token_revokes_it(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('t')->plainTextToken;

        $this->withToken($token)->postJson('/api/v1/auth/logout')->assertNoContent();
        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_no_public_registration(): void
    {
        foreach (['/register', '/api/register', '/api/v1/register', '/api/v1/auth/register'] as $uri) {
            $this->postJson($uri, $this->setup)->assertNotFound();
        }
    }

    public function test_login_is_rate_limited(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->spa()->postJson('/api/v1/auth/login', ['email' => 'x@example.com', 'password' => 'bad'])->assertUnprocessable();
        }
        $this->spa()->postJson('/api/v1/auth/login', ['email' => 'x@example.com', 'password' => 'bad'])->assertStatus(429);
    }

    public function test_api_token_works_with_ulid_users(): void
    {
        $token = User::factory()->create()->createToken('t')->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/user')->assertOk();
    }

    public function test_failed_logins_lock_the_email_across_ips_and_identically_for_unknown_emails(): void
    {
        User::factory()->create(['email' => 'a@example.com', 'password' => 'correct-horse-battery']);
        foreach (['a@example.com', 'ghost@example.com'] as $email) {
            foreach (range(1, 5) as $n) {
                $this->withServerVariables(['REMOTE_ADDR' => "10.0.{$n}.".strlen($email)])->spa()->postJson('/api/v1/auth/login', ['email' => $email, 'password' => 'bad'])->assertUnprocessable();
            }
            // Even the right password is refused while locked, from a fresh IP, and the answer is the same for both emails.
            $res = $this->withServerVariables(['REMOTE_ADDR' => '10.9.9.9'])->spa()->postJson('/api/v1/auth/login', ['email' => strtoupper($email), 'password' => 'correct-horse-battery']);
            $res->assertStatus(429);
            $this->assertNotNull($res->headers->get('Retry-After'));
        }
    }

    public function test_successful_login_clears_the_failure_count(): void
    {
        User::factory()->create(['email' => 'a@example.com', 'password' => 'correct-horse-battery']);
        foreach (range(1, 4) as $n) {
            $this->withServerVariables(['REMOTE_ADDR' => "10.1.{$n}.1"])->spa()->postJson('/api/v1/auth/login', ['email' => 'a@example.com', 'password' => 'bad'])->assertUnprocessable();
        }
        $this->withServerVariables(['REMOTE_ADDR' => '10.1.9.1'])->spa()->postJson('/api/v1/auth/login', ['email' => 'a@example.com', 'password' => 'correct-horse-battery'])->assertOk();
        foreach (range(1, 4) as $n) {
            $this->withServerVariables(['REMOTE_ADDR' => "10.2.{$n}.1"])->spa()->postJson('/api/v1/auth/login', ['email' => 'a@example.com', 'password' => 'bad'])->assertUnprocessable();
        }
    }
}
