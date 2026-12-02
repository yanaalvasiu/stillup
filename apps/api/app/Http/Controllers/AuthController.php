<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    private const SETUP_LOCK = 7_301_001;

    public function setupStatus(): JsonResponse
    {
        return response()->json(['data' => ['installed' => User::exists()]]);
    }

    /** Creates the first owner. Open only while no user exists. */
    public function setup(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email:rfc', 'max:255'],
            'password' => ['required', 'string', 'min:12', 'confirmed'],
            'workspace_name' => ['required', 'string', 'max:255'],
        ]);

        $user = DB::transaction(function () use ($data) {
            // Serializes concurrent setup calls: the loser waits, then sees the user and gets 409.
            DB::select('select pg_advisory_xact_lock(?)', [self::SETUP_LOCK]);
            if (User::exists()) {
                abort(409, 'Already installed.');
            }

            $user = User::create(['name' => $data['name'], 'email' => $data['email'], 'password' => $data['password']]);
            Workspace::create(['name' => $data['workspace_name']])
                ->members()->create(['user_id' => $user->id, 'role' => Role::Owner]);

            return $user;
        });

        Auth::guard('web')->login($user);
        $request->session()->regenerate();

        return response()->json(['data' => $this->present($user)], 201);
    }

    public function login(Request $request): JsonResponse
    {
        $credentials = $request->validate(['email' => ['required', 'email'], 'password' => ['required', 'string']]);

        if (! Auth::guard('web')->attempt($credentials)) {
            throw ValidationException::withMessages(['email' => [__('auth.failed')]]);
        }
        $request->session()->regenerate();

        return response()->json(['data' => $this->present($request->user('web'))]);
    }

    public function logout(Request $request): JsonResponse
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(null, 204);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->present($request->user())]);
    }

    private function present(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'workspaces' => $user->memberships()->with('workspace')->get()->map(fn ($m) => [
                'id' => $m->workspace_id,
                'name' => $m->workspace->name,
                'role' => $m->role->value,
            ])->all(),
        ];
    }
}
