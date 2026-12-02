<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Database\QueryException;
use Tests\TestCase;

class MemberTest extends TestCase
{
    use RefreshDatabase;

    private Workspace $ws;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ws = Workspace::create(['name' => 'Acme']);
    }

    private function member(Role $role, ?Workspace $ws = null): WorkspaceMember
    {
        return ($ws ?? $this->ws)->members()->create(['user_id' => User::factory()->create()->id, 'role' => $role]);
    }

    private function url(WorkspaceMember $m, ?Workspace $ws = null): string
    {
        return '/api/v1/workspaces/'.($ws ?? $this->ws)->id.'/members/'.$m->id;
    }

    public function test_list_requires_membership_and_hides_other_workspaces(): void
    {
        $viewer = $this->member(Role::Viewer);
        $other = Workspace::create(['name' => 'Other']);

        $this->actingAs($viewer->user, 'sanctum')->getJson("/api/v1/workspaces/{$this->ws->id}/members")->assertOk()->assertJsonCount(1, 'data');
        $this->actingAs($viewer->user, 'sanctum')->getJson("/api/v1/workspaces/{$other->id}/members")->assertNotFound();
    }

    public function test_member_cannot_touch_member_of_another_workspace(): void
    {
        $owner = $this->member(Role::Owner);
        $other = Workspace::create(['name' => 'Other']);
        $victim = $this->member(Role::Viewer, $other);

        $this->actingAs($owner->user, 'sanctum')->deleteJson($this->url($victim))->assertNotFound();
        $this->assertModelExists($victim);
    }

    public function test_editor_cannot_manage_but_admin_can(): void
    {
        $target = $this->member(Role::Viewer);

        $this->actingAs($this->member(Role::Editor)->user, 'sanctum')->patchJson($this->url($target), ['role' => 'editor'])->assertForbidden();
        $this->actingAs($this->member(Role::Admin)->user, 'sanctum')->patchJson($this->url($target), ['role' => 'editor'])
            ->assertOk()->assertJsonPath('data.role', 'editor');
    }

    public function test_admin_cannot_grant_or_touch_owner(): void
    {
        $admin = $this->member(Role::Admin);
        $owner = $this->member(Role::Owner);
        $viewer = $this->member(Role::Viewer);

        $this->actingAs($admin->user, 'sanctum')->patchJson($this->url($viewer), ['role' => 'owner'])->assertForbidden();
        $this->actingAs($admin->user, 'sanctum')->deleteJson($this->url($owner))->assertForbidden();
    }

    public function test_last_owner_cannot_be_demoted_or_removed(): void
    {
        $owner = $this->member(Role::Owner);
        $this->actingAs($owner->user, 'sanctum');

        $this->patchJson($this->url($owner), ['role' => 'admin'])->assertStatus(409);
        $this->deleteJson($this->url($owner))->assertStatus(409);

        $second = $this->member(Role::Owner);
        $this->patchJson($this->url($owner), ['role' => 'admin'])->assertOk();
        $this->actingAs($second->user, 'sanctum')->deleteJson($this->url($second))->assertStatus(409);
    }

    public function test_invalid_role_rejected(): void
    {
        $owner = $this->member(Role::Owner);

        $this->actingAs($owner->user, 'sanctum')->patchJson($this->url($owner), ['role' => 'god'])->assertUnprocessable();
    }

    public function test_database_enforces_role_and_unique_membership(): void
    {
        $m = $this->member(Role::Viewer);

        $this->expectException(QueryException::class);
        $this->ws->members()->create(['user_id' => $m->user_id, 'role' => Role::Viewer]);
    }

    public function test_database_rejects_unknown_role(): void
    {
        $this->expectException(QueryException::class);
        \DB::table('workspace_members')->insert([
            'id' => (string) \Illuminate\Support\Str::ulid(), 'workspace_id' => $this->ws->id,
            'user_id' => User::factory()->create()->id, 'role' => 'god',
        ]);
    }
}
