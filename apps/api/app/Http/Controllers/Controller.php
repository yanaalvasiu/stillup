<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;

abstract class Controller
{
    /** Sanctum only starts a session for origins in SANCTUM_STATEFUL_DOMAINS; fail before any write. */
    protected function requireSession(Request $request): void
    {
        abort_unless($request->hasSession(), 400, 'Request origin is not a stateful domain. Add it to SANCTUM_STATEFUL_DOMAINS.');
    }
}
