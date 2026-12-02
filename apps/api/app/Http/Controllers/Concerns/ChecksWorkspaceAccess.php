<?php

namespace App\Http\Controllers\Concerns;

use App\Enums\Role;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use Illuminate\Http\Request;

trait ChecksWorkspaceAccess
{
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
}
