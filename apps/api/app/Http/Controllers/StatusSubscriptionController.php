<?php

namespace App\Http\Controllers;

use App\Models\StatusSubscriber;
use App\Models\Workspace;
use App\Notifications\StatusConfirmNotification;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Public, double opt-in. Subscribing always looks the same (202), so it never reveals whether an address is already subscribed. */
class StatusSubscriptionController extends Controller
{
    public function store(Request $request, Workspace $workspace): JsonResponse
    {
        abort_unless($workspace->monitors()->where('published', true)->exists(), 404);
        $email = Str::lower($request->validate(['email' => ['required', 'email:rfc', 'max:255']])['email']);

        $s = StatusSubscriber::firstOrCreate(['workspace_id' => $workspace->id, 'email' => $email]);
        // Queued, so timing and mail failures look the same for every address. Resends are spaced out so one address cannot be flooded.
        if (! $s->confirmed_at && ($s->wasRecentlyCreated || $s->updated_at->lt(now()->subMinutes(15)))) {
            $s->touch();
            Notification::route('mail', $email)->notify(new StatusConfirmNotification($workspace->name, $s->token('confirm')));
        }

        return response()->json(['data' => ['status' => 'check your email']], 202);
    }

    public function confirm(Request $request): JsonResponse
    {
        $s = $this->find($request, 'confirm');
        $s->confirmed_at ??= CarbonImmutable::now();
        $s->save();

        return response()->json(['data' => ['subscribed' => true]]);
    }

    /** Idempotent: a repeat still succeeds. */
    public function unsubscribe(Request $request): JsonResponse
    {
        $this->find($request, 'unsubscribe')->delete();

        return response()->json(['data' => ['subscribed' => false]]);
    }

    private function find(Request $request, string $purpose): StatusSubscriber
    {
        $token = $request->validate(['token' => ['required', 'string', 'max:200']])['token'];

        return StatusSubscriber::fromToken($token, $purpose)
            ?? throw ValidationException::withMessages(['token' => ['This link is not valid.']]);
    }
}
