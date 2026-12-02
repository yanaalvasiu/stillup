<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

class HealthTest extends TestCase
{
    public function test_live_is_ok(): void
    {
        $this->getJson('/api/v1/health/live')->assertOk()->assertExactJson(['status' => 'ok']);
    }

    public function test_ready_reports_each_dependency(): void
    {
        Redis::shouldReceive('connection->ping')->andReturn(true);

        $this->getJson('/api/v1/health/ready')
            ->assertOk()
            ->assertExactJson(['status' => 'ok', 'checks' => ['database' => 'ok', 'redis' => 'ok']]);
    }

    public function test_ready_is_503_without_leaking_errors_when_redis_down(): void
    {
        Redis::shouldReceive('connection->ping')->andThrow(new \RuntimeException('secret-host:6379 refused'));

        $this->getJson('/api/v1/health/ready')
            ->assertStatus(503)
            ->assertExactJson(['status' => 'fail', 'checks' => ['database' => 'ok', 'redis' => 'fail']]);
    }

    public function test_user_endpoint_requires_auth(): void
    {
        $this->getJson('/api/v1/user')->assertUnauthorized();
    }
}
