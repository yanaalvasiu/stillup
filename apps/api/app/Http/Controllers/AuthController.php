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
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

class AuthController extends Controller
{
    private const SETUP_LOCK = 'stillup:setup';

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
            'timezone' => ['sometimes', 'string', 'timezone:all'],
        ]);

        // Serializes concurrent setup calls: the loser waits, then sees the committed user and gets 409.
        // Taken outside the transaction and released in finally, so it can never outlive the request.
        abort_unless(DB::selectOne('select get_lock(?, 10) as l', [self::SETUP_LOCK])->l, 503, 'Setup is busy, retry.');
        try {
            $user = DB::transaction(function () use ($data) {
                if (User::exists()) {
                    abort(409, 'Already installed.');
                }

                $user = User::create(['name' => $data['name'], 'email' => $data['email'], 'password' => $data['password']]);
                Workspace::create(['name' => $data['workspace_name'], 'timezone' => $data['timezone'] ?? 'UTC'])
                    ->members()->create(['user_id' => $user->id, 'role' => Role::Owner]);

                return $user;
            });
        } finally {
            DB::select('select release_lock(?)', [self::SETUP_LOCK]);
        }

        Auth::guard('web')->login($user);
        $request->session()->regenerate();

        return response()->json(['data' => $user->summary()], 201);
    }

    public function login(Request $request): JsonResponse
    {
        $this->requireSession($request);
        $credentials = $request->validate(['email' => ['required', 'email'], 'password' => ['required', 'string']]);
        $credentials['email'] = Str::lower($credentials['email']);

        // Per submitted email, whether or not it has an account, so a lockout reveals nothing. The route's IP throttle stays in front.
        $key = 'login-fail:'.sha1($credentials['email']);
        abort_if(RateLimiter::tooManyAttempts($key, 5), 429, 'Too many attempts. Try again later.', ['Retry-After' => RateLimiter::availableIn($key)]);

        if (! Auth::guard('web')->attempt($credentials)) {
            RateLimiter::hit($key, 900);
            throw ValidationException::withMessages(['email' => [__('auth.failed')]]);
        }
        RateLimiter::clear($key);
        $request->session()->regenerate();

        return response()->json(['data' => $request->user('web')->summary()]);
    }

    /** Always 202: the response must not reveal whether the email has an account. */
    public function forgotPassword(Request $request): JsonResponse
    {
        $credentials = $request->validate(['email' => ['required', 'email']]);
        $credentials['email'] = Str::lower($credentials['email']);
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

        $data['email'] = Str::lower($data['email']);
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
        return response()->json(['data' => $request->user()->summary()]);
    }
}
