<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceInvitation;
use App\Notifications\WorkspaceInvitationNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class InvitationTest extends TestCase
{
    use RefreshDatabase;

    private Workspace $ws;

    private string $pw = 'correct-horse-battery';

    protected function setUp(): void
    {
        parent::setUp();
        $this->ws = Workspace::create(['name' => 'Acme']);
        Notification::fake();
    }

    private function as(Role $role): User
    {
        $user = User::factory()->create();
        $this->ws->members()->create(['user_id' => $user->id, 'role' => $role]);

        return $user;
    }

    /** Invites $email and returns the emailed token. */
    private function invite(string $email, string $role = 'viewer', Role $by = Role::Admin): string
    {
        $this->actingAs($this->as($by), 'sanctum')->postJson("/api/v1/workspaces/{$this->ws->id}/invitations", ['email' => $email, 'role' => $role])->assertCreated();
        $this->app['auth']->forgetGuards(); // actingAs would otherwise stay signed in for later requests
        $token = null;
        Notification::assertSentOnDemand(WorkspaceInvitationNotification::class, function ($n) use ($email, &$token) {
            $token = $n->token;

            return $n->email === strtolower($email);
        });

        return $token;
    }

    private function accept(string $token, string $email, array $extra = [])
    {
        return $this->withHeader('Origin', 'http://localhost')->postJson('/api/v1/invitations/accept', ['token' => $token, 'email' => $email] + $extra);
    }

    private function newAccount(): array
    {
        return ['name' => 'Bo', 'password' => $this->pw, 'password_confirmation' => $this->pw];
    }

    public function test_invite_stores_only_a_hash_and_never_returns_the_token(): void
    {
        $token = $this->invite('Bo@Example.com', 'editor');

        $row = WorkspaceInvitation::first();
        $this->assertSame('bo@example.com', $row->email);
        $this->assertSame(hash('sha256', $token), $row->token_hash);
        $this->assertStringNotContainsString($token, json_encode($row->toArray()));
    }

    public function test_only_managers_invite_and_only_owners_grant_owner(): void
    {
        $url = "/api/v1/workspaces/{$this->ws->id}/invitations";
        $body = ['email' => 'x@example.com', 'role' => 'viewer'];

        $this->actingAs($this->as(Role::Editor), 'sanctum')->postJson($url, $body)->assertForbidden();
        $this->actingAs($this->as(Role::Admin), 'sanctum')->postJson($url, ['role' => 'owner'] + $body)->assertForbidden();
        $this->actingAs($this->as(Role::Owner), 'sanctum')->postJson($url, ['role' => 'owner'] + $body)->assertCreated();
        $this->actingAs(User::factory()->create(), 'sanctum')->postJson($url, $body)->assertNotFound();
    }

    public function test_cannot_invite_existing_member_and_reinvite_replaces_old_link(): void
    {
        $member = $this->as(Role::Viewer);
        $this->actingAs($this->as(Role::Admin), 'sanctum')
            ->postJson("/api/v1/workspaces/{$this->ws->id}/invitations", ['email' => $member->email, 'role' => 'viewer'])->assertStatus(409);

        $old = $this->invite('bo@example.com');
        $new = $this->invite('BO@example.com');

        $this->assertSame(1, WorkspaceInvitation::count());
        $this->accept($old, 'bo@example.com', $this->newAccount())->assertUnprocessable();
        $this->accept($new, 'bo@example.com', $this->newAccount())->assertCreated();
    }

    public function test_accept_creates_account_membership_and_session_and_is_single_use(): void
    {
        $token = $this->invite('bo@example.com', 'editor');

        $this->accept($token, 'bo@example.com', $this->newAccount())
            ->assertCreated()->assertJsonPath('data.workspaces.0.role', 'editor');
        $this->withHeader('Origin', 'http://localhost')->getJson('/api/v1/user')->assertOk()->assertJsonPath('data.email', 'bo@example.com');
        $this->assertNotNull(User::where('email', 'bo@example.com')->value('email_verified_at'));

        $this->app['auth']->forgetGuards();
        $this->accept($token, 'bo@example.com', $this->newAccount())->assertUnprocessable();
        $this->assertSame(1, User::where('email', 'bo@example.com')->count());
    }

    public function test_accept_rejects_wrong_email_expired_and_weak_password(): void
    {
        $token = $this->invite('bo@example.com');

        $this->accept($token, 'other@example.com', $this->newAccount())->assertUnprocessable();
        $this->accept($token, 'bo@example.com', ['password' => 'short', 'password_confirmation' => 'short', 'name' => 'Bo'])->assertUnprocessable();

        WorkspaceInvitation::query()->update(['expires_at' => now()->subMinute()]);
        $this->accept($token, 'bo@example.com', $this->newAccount())->assertUnprocessable();
        $this->assertSame(0, User::where('email', 'bo@example.com')->count());
    }

    public function test_accept_without_stateful_origin_writes_nothing(): void
    {
        $token = $this->invite('bo@example.com');

        $this->postJson('/api/v1/invitations/accept', ['token' => $token, 'email' => 'bo@example.com'] + $this->newAccount())->assertStatus(400);
        $this->assertNull(WorkspaceInvitation::first()->accepted_at);
        $this->assertSame(0, User::where('email', 'bo@example.com')->count());
    }

    public function test_existing_account_must_be_signed_in_as_the_invitee(): void
    {
        $bo = User::factory()->create(['email' => 'bo@example.com']);
        $token = $this->invite('bo@example.com', 'admin');

        $this->accept($token, 'bo@example.com')->assertUnauthorized();
        $this->actingAs(User::factory()->create(), 'sanctum');
        $this->accept($token, 'bo@example.com')->assertForbidden();
        $this->actingAs($bo, 'sanctum');
        $this->accept($token, 'bo@example.com')->assertOk()->assertJsonPath('data.workspaces.0.role', 'admin');
    }

    public function test_revoke_kills_the_link_and_accepted_invites_cannot_be_revoked(): void
    {
        $token = $this->invite('bo@example.com');
        $invitation = WorkspaceInvitation::first();
        $admin = $this->as(Role::Admin);

        $this->actingAs($admin, 'sanctum')->deleteJson("/api/v1/workspaces/{$this->ws->id}/invitations/{$invitation->id}")->assertNoContent();
        $this->accept($token, 'bo@example.com', $this->newAccount())->assertUnprocessable();

        $token = $this->invite('cy@example.com');
        $this->accept($token, 'cy@example.com', ['name' => 'Cy'] + $this->newAccount() + [])->assertCreated();
        $done = WorkspaceInvitation::where('email', 'cy@example.com')->first();
        $this->app['auth']->forgetGuards();
        $this->actingAs($admin, 'sanctum')->deleteJson("/api/v1/workspaces/{$this->ws->id}/invitations/{$done->id}")->assertNotFound();
    }

    public function test_list_shows_only_pending_to_managers_and_cannot_cross_workspaces(): void
    {
        $this->invite('bo@example.com');
        $other = Workspace::create(['name' => 'Other']);
        $otherAdmin = User::factory()->create();
        $other->members()->create(['user_id' => $otherAdmin->id, 'role' => Role::Admin]);

        $this->actingAs($this->as(Role::Viewer), 'sanctum')->getJson("/api/v1/workspaces/{$this->ws->id}/invitations")->assertForbidden();
        $this->actingAs($this->as(Role::Admin), 'sanctum')->getJson("/api/v1/workspaces/{$this->ws->id}/invitations")->assertOk()->assertJsonCount(1, 'data');
        $this->actingAs($otherAdmin, 'sanctum')->getJson("/api/v1/workspaces/{$this->ws->id}/invitations")->assertNotFound();

        $inv = WorkspaceInvitation::first();
        $this->actingAs($otherAdmin, 'sanctum')->deleteJson("/api/v1/workspaces/{$other->id}/invitations/{$inv->id}")->assertNotFound();
        $this->assertModelExists($inv);
    }

    public function test_accept_is_not_an_account_oracle(): void
    {
        User::factory()->create(['email' => 'known@example.com']);
        $signedOut = [
            $this->accept('garbage', 'known@example.com', $this->newAccount()),
            $this->accept('garbage', 'unknown@example.com', $this->newAccount()),
        ];
        $this->actingAs(User::factory()->create(), 'sanctum');
        $signedIn = [
            $this->accept('garbage', 'known@example.com', $this->newAccount()),
            $this->accept('garbage', 'unknown@example.com', $this->newAccount()),
        ];

        foreach ([$signedOut, $signedIn] as [$known, $unknown]) {
            $this->assertSame(422, $known->status());
            $this->assertSame($known->json(), $unknown->json());
        }
    }

    public function test_emails_are_case_insensitive_at_sign_in(): void
    {
        User::factory()->create(['email' => 'Bo@Example.com', 'password' => $this->pw]);

        $this->withHeader('Origin', 'http://localhost')->postJson('/api/v1/auth/login', ['email' => 'BO@example.COM', 'password' => $this->pw])->assertOk();
    }

    public function test_database_allows_one_pending_invitation_per_workspace_and_email(): void
    {
        $owner = $this->as(Role::Owner);
        $row = fn (string $email, string $hash) => ['workspace_id' => $this->ws->id, 'invited_by' => $owner->id, 'email' => $email, 'role' => 'viewer',
            'token_hash' => str_repeat($hash, 64), 'expires_at' => now()->addDay()];
        WorkspaceInvitation::forceCreate($row('a@x.test', 'a'))->forceFill(['accepted_at' => now()])->save();
        WorkspaceInvitation::forceCreate($row('A@x.test', 'b')); // accepted rows don't block a new pending one
        $this->expectException(\Illuminate\Database\QueryException::class);
        WorkspaceInvitation::forceCreate($row('a@X.test', 'c')); // same email, different case
    }
}
