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
}
