<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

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
        $this->requireSession($request);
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
        $this->requireSession($request);
        $credentials = $request->validate(['email' => ['required', 'email'], 'password' => ['required', 'string']]);

        if (! Auth::guard('web')->attempt($credentials)) {
            throw ValidationException::withMessages(['email' => [__('auth.failed')]]);
        }
        $request->session()->regenerate();

        return response()->json(['data' => $this->present($request->user('web'))]);
    }

    /** Always 202: the response must not reveal whether the email has an account. */
    public function forgotPassword(Request $request): JsonResponse
    {
        $credentials = $request->validate(['email' => ['required', 'email']]);
        // After the response, so a known email (token hash + mail) is not slower than an unknown one.
        defer(fn () => Password::sendResetLink($credentials));

        return response()->json(['data' => ['message' => 'If that email has an account, a reset link is on its way.']], 202);
    }

    public function resetPassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'email'],
            'password' => ['required', 'string', 'min:12', 'confirmed'],
        ]);

        $status = Password::reset($data + ['password_confirmation' => $request->password_confirmation], function (User $user, string $password) {
            $user->forceFill(['password' => $password, 'remember_token' => Str::random(60)])->save();
            $user->tokens()->delete(); // a reset must cut off anyone holding the old credentials
        });

        if ($status !== Password::PasswordReset) {
            throw ValidationException::withMessages(['email' => [__($status)]]);
        }

        return response()->json(['data' => ['message' => 'Password updated. You can sign in now.']]);
    }

    public function logout(Request $request): JsonResponse
    {
        if ($request->hasSession()) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        } elseif (($token = $request->user()->currentAccessToken()) instanceof PersonalAccessToken) {
            $token->delete();
        }

        return response()->json(null, 204);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->present($request->user())]);
    }

    /** Sanctum only starts a session for origins in SANCTUM_STATEFUL_DOMAINS; fail before any write. */
    private function requireSession(Request $request): void
    {
        abort_unless($request->hasSession(), 400, 'Request origin is not a stateful domain. Add it to SANCTUM_STATEFUL_DOMAINS.');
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
