<?php

namespace App\Monitoring;

use App\Mail\AlertMail;
use App\Models\AlertChannel;
use App\Models\AlertDelivery;
use App\Models\WorkspaceMember;
use App\Support\SafeWebhook;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/**
 * Drains the outbox. At-least-once: a row is marked sent only after the receiver accepts it, and a claim
 * that is never finished expires after LOCK_SECONDS and is retried.
 */
class AlertDispatcher
{
    // Worst case per row is ~8s (3s connect + 5s read), so 10 rows stay well inside LOCK_SECONDS.
    private const BATCH = 10;

    private const LOCK_SECONDS = 120;

    private const MAX_ATTEMPTS = 8;

    public function run(CarbonImmutable $now): int
    {
        $rows = DB::transaction(function () use ($now) {
            $rows = AlertDelivery::whereNull('sent_at')->whereNull('failed_at')
                ->where('next_attempt_at', '<=', $now)
                ->where(fn ($q) => $q->whereNull('locked_until')->orWhere('locked_until', '<', $now))
                ->orderBy('id')->limit(self::BATCH)->lock('FOR UPDATE SKIP LOCKED')->get();
            AlertDelivery::whereIn('id', $rows->pluck('id'))->update(['locked_until' => $now->addSeconds(self::LOCK_SECONDS)]);

            return $rows;
        });

        foreach ($rows as $row) {
            $channel = AlertChannel::find($row->channel_id);
            try {
                if ($channel === null) {
                    throw new PermanentDeliveryFailure('Channel was removed.');
                }
                $this->send($channel, $row->payload, $row->id, $row->event);
                AlertDelivery::whereKey($row->id)->update(['sent_at' => $now, 'locked_until' => null, 'last_error' => null]);
            } catch (Throwable $e) {
                $attempts = $row->attempts + 1;
                $permanent = $e instanceof PermanentDeliveryFailure || $attempts >= self::MAX_ATTEMPTS;
                // Query builder, not the model: $row was loaded before the claim set locked_until, so a model save would skip it.
                AlertDelivery::whereKey($row->id)->update([
                    'attempts' => $attempts,
                    'locked_until' => null,
                    'last_error' => Str::limit(class_basename($e).': '.$e->getMessage(), 500),
                    'next_attempt_at' => $now->addSeconds(min(3600, 10 * 2 ** $attempts)),
                    'failed_at' => $permanent ? $now : null,
                ]);
            }
        }

        return $rows->count();
    }

    /** Sends one message. Throws on failure; the caller decides whether to retry. */
    public function send(AlertChannel $channel, array $payload, int|string $deliveryId, string $event): void
    {
        match ($channel->type) {
            'email' => $this->sendEmail($channel, $payload, $event),
            'discord' => $this->sendDiscord($channel, $payload, $event),
            'telegram' => $this->sendTelegram($channel, $payload, $event),
            default => $this->sendWebhook($channel, $payload, $deliveryId, $event),
        };
    }

    private function subject(array $payload, string $event): string
    {
        $title = $payload['incident']['monitor'];

        return match ($event) {
            'opened' => "Down: {$title}",
            'acknowledged' => "Acknowledged: {$title}",
            'test' => "Test alert: {$title}",
            default => "Resolved: {$title}",
        };
    }

    private function chatText(array $payload, string $event): string
    {
        return $this->subject($payload, $event)."\nIncident {$payload['incident']['id']} is {$payload['incident']['status']}.\nStarted: {$payload['incident']['started_at']}";
    }

    private function sendDiscord(AlertChannel $channel, array $payload, string $event): void
    {
        // allowed_mentions empty: a monitor name must never ping @everyone.
        $this->check(fn () => Http::timeout(5)->connectTimeout(3)->withoutRedirecting()
            ->post($channel->config['url'], ['content' => Str::limit($this->chatText($payload, $event), 1900, ''), 'allowed_mentions' => ['parse' => []]]));
    }

    private function sendTelegram(AlertChannel $channel, array $payload, string $event): void
    {
        $this->check(fn () => Http::timeout(5)->connectTimeout(3)->withoutRedirecting()
            ->post("https://api.telegram.org/bot{$channel->config['bot_token']}/sendMessage", [
                'chat_id' => $channel->config['chat_id'],
                'text' => Str::limit($this->chatText($payload, $event), 4000, ''),
                'disable_web_page_preview' => true,
            ]));
    }

    /** 429 and 5xx are worth retrying; any other non-2xx will not get better. */
    private function check(\Closure $send): void
    {
        try {
            $status = $send()->status();
        } catch (\Illuminate\Http\Client\ConnectionException) {
            // The library's message embeds the request URL, which holds the Discord token or Telegram bot token. last_error is stored.
            throw new \RuntimeException('Could not reach the receiver.');
        }
        if ($status === 429 || $status >= 500) {
            throw new \RuntimeException("Receiver returned {$status}.");
        }
        if ($status < 200 || $status >= 300) {
            throw new PermanentDeliveryFailure("Receiver returned {$status}.");
        }
    }

    private function sendEmail(AlertChannel $channel, array $payload, string $event): void
    {
        $emails = WorkspaceMember::where('workspace_id', $channel->workspace_id)->with('user')->get()
            ->map(fn ($m) => $m->user?->email)->filter()->values()->all();
        if ($emails === []) {
            throw new PermanentDeliveryFailure('No recipients.');
        }
        $subject = $this->subject($payload, $event);
        $body = "{$subject}\n\nIncident {$payload['incident']['id']} is {$payload['incident']['status']}.\nStarted: {$payload['incident']['started_at']}\n";
        Mail::to($emails)->send(new AlertMail($subject, $body));
    }

    private function sendWebhook(AlertChannel $channel, array $payload, int|string $deliveryId, string $event): void
    {
        $body = json_encode(['id' => (string) $deliveryId, 'event' => $event] + $payload, JSON_THROW_ON_ERROR);
        $this->post($channel->config, $body, (string) $deliveryId);
    }

    /** @param  array{url: string, secret: string}  $config */
    public function post(array $config, string $body, string $deliveryId): void
    {
        ['host' => $host, 'port' => $port, 'ip' => $ip] = SafeWebhook::pin($config['url']); // re-checked at send time
        $ts = (string) time();
        $signature = hash_hmac('sha256', $ts.'.'.$body, $config['secret']);

        $res = Http::timeout(5)->connectTimeout(3)->withoutRedirecting()
            // Pin the connection to the checked address. An IP literal needs no pinning (and CURLOPT_RESOLVE would be malformed for IPv6).
            ->withOptions(filter_var($host, FILTER_VALIDATE_IP) ? [] : ['curl' => [CURLOPT_RESOLVE => [(str_contains($host, ':') ? "[{$host}]" : $host).":{$port}:{$ip}"]]])
            ->withHeaders([
                'X-Stillup-Delivery' => $deliveryId,
                'X-Stillup-Timestamp' => $ts,
                'X-Stillup-Signature' => "sha256={$signature}",
            ])
            ->withBody($body, 'application/json')
            ->post($config['url']);

        if ($res->status() === 429 || $res->serverError()) {
            throw new \RuntimeException("Receiver returned {$res->status()}.");
        }
        if (! $res->successful()) {
            throw new PermanentDeliveryFailure("Receiver returned {$res->status()}.");
        }
    }
}
