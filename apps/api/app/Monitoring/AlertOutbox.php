<?php

namespace App\Monitoring;

use App\Models\AlertChannel;
use App\Models\AlertDelivery;
use App\Models\Incident;
use App\Models\MaintenanceWindow;
use App\Models\Monitor;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Writes one outbox row per (incident event, channel). Call inside the same transaction as the
 * incident transition so a rolled-back transition leaves nothing to send.
 */
class AlertOutbox
{
    public static function enqueue(Incident $incident, string $event, Monitor $m, CarbonImmutable $now): void
    {
        // Monitors in maintenance send nothing.
        if (MaintenanceWindow::where('monitor_id', $m->id)->where('starts_at', '<=', $now)->where('ends_at', '>', $now)->exists()) {
            return;
        }

        // Derived from the transition, not read from the model: a fresh Incident does not load its DB default.
        $status = match ($event) {
            'acknowledged' => 'acknowledged',
            'resolved' => 'resolved',
            default => 'open',
        };
        $payload = json_encode([
            'event' => $event,
            'incident' => [
                'id' => $incident->id,
                'monitor' => $m->name,
                'status' => $status,
                'started_at' => $incident->started_at?->toIso8601String(),
                'acknowledged_at' => $incident->acknowledged_at?->toIso8601String(),
                'resolved_at' => $incident->resolved_at?->toIso8601String(),
            ],
        ], JSON_THROW_ON_ERROR);

        foreach (AlertChannel::where('workspace_id', $m->workspace_id)->get() as $channel) {
            // Acknowledge and resolve only pair with channels that were told about the opening.
            if ($event !== 'opened' && ! AlertDelivery::where('incident_id', $incident->id)->where('channel_id', $channel->id)->where('event', 'opened')->exists()) {
                continue;
            }
            DB::table('alert_deliveries')->insertOrIgnore([
                'dedupe_key' => "{$incident->id}:{$event}:{$channel->id}",
                'channel_id' => $channel->id,
                'incident_id' => $incident->id,
                'event' => $event,
                'payload' => $payload,
                'next_attempt_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }
}
