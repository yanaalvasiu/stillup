<?php

namespace App\Http\Middleware;

use App\Models\Probe;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Probe bearer tokens are separate from Sanctum user tokens: looked up only in `probes`, by hash. */
class AuthenticateProbe
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->bearerToken();
        $probe = $token ? Probe::where('token_hash', hash('sha256', $token))->first() : null;
        if (! $probe) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }
        if (! $probe->last_seen_at || $probe->last_seen_at->lt(now()->subSeconds(30))) {
            $probe->forceFill(['last_seen_at' => now()])->save();
        }
        $request->attributes->set('probe', $probe);

        return $next($request);
    }
}
