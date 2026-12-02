<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Http\Controllers\Concerns\ChecksWorkspaceAccess;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceInvitation;
use App\Notifications\WorkspaceInvitationNotification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class InvitationController extends Controller
{
    use ChecksWorkspaceAccess;

    private const TTL_DAYS = 7;

    public function index(Request $request, Workspace $workspace): JsonResponse
    {
        $this->actor($request, $workspace, manage: true);

        $pending = $workspace->invitations()->whereNull('accepted_at')->orderBy('created_at')->get()
            ->map(fn ($i) => $this->present($i))->all();

        return response()->json(['data' => $pending]);
    }

    public function store(Request $request, Workspace $workspace): JsonResponse
    {
        $actor = $this->actor($request, $workspace, manage: true);
        $data = $request->validate([
            'email' => ['required', 'email:rfc', 'max:255'],
            'role' => ['required', Rule::enum(Role::class)],
        ]);
        $role = Role::from($data['role']);
        $this->authorizeChange($actor->role, Role::Viewer, $role);

        $email = Str::lower($data['email']);
        $already = $workspace->members()->whereHas('user', fn ($q) => $q->whereRaw('lower(email) = ?', [$email]))->exists();
        abort_if($already, 409, 'That person is already a member.');

        $token = Str::random(48);
        $invitation = DB::transaction(function () use ($workspace, $actor, $email, $role, $token) {
            // Re-inviting replaces the pending invitation, which also invalidates its old link.
            $workspace->invitations()->whereNull('accepted_at')->whereRaw('lower(email) = ?', [$email])->delete();

            return $workspace->invitations()->create([
                'invited_by' => $actor->user_id, 'email' => $email, 'role' => $role,
                'token_hash' => WorkspaceInvitation::hash($token), 'expires_at' => now()->addDays(self::TTL_DAYS),
            ]);
        });

        Notification::route('mail', $email)->notify(new WorkspaceInvitationNotification($workspace->name, $role->value, $token, $email));

        return response()->json(['data' => $this->present($invitation)], 201);
    }

    public function destroy(Request $request, Workspace $workspace, WorkspaceInvitation $invitation): JsonResponse
    {
        $actor = $this->actor($request, $workspace, manage: true);
        abort_if($invitation->accepted_at !== null, 404);
        $this->authorizeChange($actor->role, $invitation->role);
        $invitation->delete();

        return response()->json(null, 204);
    }

    /**
     * Public. Existing account: caller must be signed in as that user. New email: creates the
     * account (the emailed token proves control of the address) and signs in.
     */
    public function accept(Request $request): JsonResponse
    {
        $data = $request->validate(['token' => ['required', 'string'], 'email' => ['required', 'email']]);
        $this->assertUsable(WorkspaceInvitation::where('token_hash', WorkspaceInvitation::hash($data['token']))->first(), $data['email']);

        $new = null;
        $existing = User::whereRaw('lower(email) = ?', [Str::lower($data['email'])])->first();

        if ($existing) {
            $signedIn = Auth::guard('sanctum')->user();
            abort_if($signedIn === null, 401, 'An account with this email exists. Sign in, then open the invitation link again.');
            abort_if($signedIn->id !== $existing->id, 403, 'This invitation is for a different account.');
        } else {
            $this->requireSession($request);
            $new = $request->validate([
                'name' => ['required', 'string', 'max:255'],
                'password' => ['required', 'string', 'min:12', 'confirmed'],
            ]);
        }

        $user = DB::transaction(function () use ($data, $existing, $new) {
            // Row lock makes the token single-use even under concurrent accepts.
            $invitation = WorkspaceInvitation::where('token_hash', WorkspaceInvitation::hash($data['token']))->lockForUpdate()->first();
            $this->assertUsable($invitation, $data['email']);

            $user = $existing ?? tap(new User(['name' => $new['name'], 'email' => $invitation->email, 'password' => $new['password']]), function (User $u) {
                $u->forceFill(['email_verified_at' => now()])->save();
            });
            $invitation->workspace->members()->firstOrCreate(['user_id' => $user->id], ['role' => $invitation->role]);
            $invitation->update(['accepted_at' => now()]);

            return $user;
        });

        if (! $existing) {
            Auth::guard('web')->login($user);
            $request->session()->regenerate();
        }

        return response()->json(['data' => $user->summary()], $existing ? 200 : 201);
    }

    /**
     * Same generic 422 for every failure, and it runs before anything reveals whether the
     * email has an account: without a valid token this endpoint must not be an account oracle.
     */
    private function assertUsable(?WorkspaceInvitation $invitation, string $email): void
    {
        $ok = $invitation && $invitation->accepted_at === null && $invitation->expires_at->isFuture()
            && Str::lower($invitation->email) === Str::lower($email);
        if (! $ok) {
            throw ValidationException::withMessages(['token' => ['This invitation is invalid or has expired.']]);
        }
    }

    private function present(WorkspaceInvitation $i): array
    {
        return ['id' => $i->id, 'email' => $i->email, 'role' => $i->role->value, 'expires_at' => $i->expires_at->toIso8601String()];
    }
}
