<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class WorkspaceMemberController extends Controller
{
    public function index(Request $request, Workspace $workspace): JsonResponse
    {
        $this->actor($request, $workspace);

        $members = $workspace->members()->with('user')->orderBy('created_at')->get()
            ->map(fn ($m) => $this->present($m))->all();

        return response()->json(['data' => $members]);
    }

    public function update(Request $request, Workspace $workspace, WorkspaceMember $member): JsonResponse
    {
        $actor = $this->actor($request, $workspace, manage: true);
        $role = Role::from($request->validate(['role' => ['required', Rule::enum(Role::class)]])['role']);
        $this->authorizeChange($actor->role, $member->role, $role);

        $member = DB::transaction(function () use ($workspace, $member, $role) {
            $member = $this->lockedMember($workspace, $member);
            $this->guardLastOwner($workspace, $member, $role);
            $member->update(['role' => $role]);

            return $member;
        });

        return response()->json(['data' => $this->present($member->load('user'))]);
    }

    public function destroy(Request $request, Workspace $workspace, WorkspaceMember $member): JsonResponse
    {
        $actor = $this->actor($request, $workspace, manage: true);
        $this->authorizeChange($actor->role, $member->role);

        DB::transaction(function () use ($workspace, $member) {
            $member = $this->lockedMember($workspace, $member);
            $this->guardLastOwner($workspace, $member, null);
            $member->delete();
        });

        return response()->json(null, 204);
    }

    /** Caller's membership. 404 (not 403) for non-members so workspace ids do not leak. */
    private function actor(Request $request, Workspace $workspace, bool $manage = false): WorkspaceMember
    {
        $actor = $workspace->members()->where('user_id', $request->user()->id)->first();
        abort_if($actor === null, 404);
        abort_if($manage && ! $actor->role->canManageMembers(), 403);

        return $actor;
    }

    /** Only owners may touch owners or grant owner. */
    private function authorizeChange(Role $actor, Role $current, ?Role $new = null): void
    {
        $touchesOwner = $current === Role::Owner || $new === Role::Owner;
        abort_if($touchesOwner && $actor !== Role::Owner, 403);
    }

    /** Re-reads the target scoped to this workspace, locking all owner rows plus the target. */
    private function lockedMember(Workspace $workspace, WorkspaceMember $member): WorkspaceMember
    {
        $workspace->members()
            ->where(fn ($q) => $q->where('role', Role::Owner->value)->orWhere('id', $member->id))
            ->lockForUpdate()->get();

        return $workspace->members()->findOrFail($member->id);
    }

    private function guardLastOwner(Workspace $workspace, WorkspaceMember $member, ?Role $new): void
    {
        if ($member->role !== Role::Owner || $new === Role::Owner) {
            return;
        }
        $owners = $workspace->members()->where('role', Role::Owner->value)->count();
        abort_if($owners <= 1, 409, 'A workspace must keep at least one owner.');
    }

    private function present(WorkspaceMember $m): array
    {
        return ['id' => $m->id, 'user' => ['id' => $m->user_id, 'name' => $m->user->name, 'email' => $m->user->email], 'role' => $m->role->value];
    }
}
