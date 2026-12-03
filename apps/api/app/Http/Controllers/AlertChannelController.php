<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ChecksWorkspaceAccess;
use App\Models\AlertChannel;
use App\Models\Workspace;
use App\Monitoring\AlertDispatcher;
use App\Support\SafeWebhook;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/** Owners and admins manage alert channels. Secrets are shown once, at creation. */
class AlertChannelController extends Controller
{
    use ChecksWorkspaceAccess;

    public function index(Request $request, Workspace $workspace): JsonResponse
    {
        $this->actor($request, $workspace, manage: true);

        return response()->json(['data' => $workspace->alertChannels()->orderBy('created_at')->get()->map(fn ($c) => $this->present($c))->all()]);
    }

    public function store(Request $request, Workspace $workspace): JsonResponse
    {
        $this->actor($request, $workspace, manage: true);
        $data = $request->validate([
            'type' => ['required', 'in:email,webhook,discord,telegram'],
            'name' => ['required', 'string', 'max:80'],
            'url' => ['required_if:type,webhook,discord', 'nullable', 'string', 'max:2048'],
            'bot_token' => ['required_if:type,telegram', 'nullable', 'string', 'regex:/^\d+:[A-Za-z0-9_-]{20,}$/'],
            'chat_id' => ['required_if:type,telegram', 'nullable', 'string', 'regex:/^(-?\d+|@[A-Za-z0-9_]{4,})$/'],
        ]);

        $config = [];
        if ($data['type'] === 'webhook') {
            $this->assertSafe($data['url']);
            $config = ['url' => $data['url'], 'secret' => 'whsec_'.Str::random(40)];
        }
        if ($data['type'] === 'discord') {
            // Fixed hosts only, so there is nothing to pin or to resolve.
            if (! preg_match('~^https://(?:discord|discordapp)\.com/api/webhooks/\d+/[A-Za-z0-9_-]+$~', $data['url'])) {
                throw ValidationException::withMessages(['url' => ['Use a Discord webhook URL (https://discord.com/api/webhooks/...).']]);
            }
            $config = ['url' => $data['url']];
        }
        if ($data['type'] === 'telegram') {
            $config = ['bot_token' => $data['bot_token'], 'chat_id' => $data['chat_id']];
        }
        $channel = $workspace->alertChannels()->create(['type' => $data['type'], 'name' => $data['name'], 'config' => $config]);

        // The only response that carries the signing secret.
        return response()->json(['data' => $this->present($channel) + ['secret' => $config['secret'] ?? null]], 201);
    }

    public function destroy(Request $request, Workspace $workspace, AlertChannel $alertChannel): JsonResponse
    {
        $this->actor($request, $workspace, manage: true);
        $alertChannel->delete();

        return response()->json(null, 204);
    }

    /** Sends one test message now, outside the outbox. Returns only success or a generic failure: never the receiver's response. */
    public function test(Request $request, Workspace $workspace, AlertChannel $alertChannel): JsonResponse
    {
        $this->actor($request, $workspace, manage: true);
        $payload = ['event' => 'test', 'incident' => ['id' => 'test', 'monitor' => 'Test', 'status' => 'open', 'started_at' => CarbonImmutable::now()->toIso8601String()]];

        try {
            app(AlertDispatcher::class)->send($alertChannel, $payload, 'test-'.Str::random(8), 'test');
        } catch (\Throwable) {
            return response()->json(['message' => 'Test delivery failed.'], 422);
        }

        return response()->json(['data' => ['delivered' => true]]);
    }

    private function assertSafe(string $url): void
    {
        try {
            SafeWebhook::pin($url);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['url' => [$e->getMessage()]]);
        }
    }

    /** Public shape: never the secret. The URL is shown so owners can tell channels apart. */
    private function present(AlertChannel $c): array
    {
        return [
            'id' => $c->id,
            'type' => $c->type,
            'name' => $c->name,
            // Discord URLs and Telegram tokens are credentials: never echoed back.
            'url' => $c->type === 'webhook' ? ($c->config['url'] ?? null) : null,
            'created_at' => $c->created_at?->toIso8601String(),
        ];
    }
}
