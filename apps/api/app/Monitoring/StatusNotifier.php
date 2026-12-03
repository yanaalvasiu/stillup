<?php

namespace App\Monitoring;

use App\Models\Incident;
use App\Models\Monitor;
use App\Models\StatusSubscriber;
use App\Notifications\StatusIncidentNotification;
use Illuminate\Support\Facades\Notification;

/** Emails confirmed status page subscribers when a published monitor's outage opens or resolves. */
class StatusNotifier
{
    public static function incident(Incident $incident, bool $resolved): void
    {
        if ($incident->condition !== 'down') {
            return;
        }
        $m = Monitor::find($incident->monitor_id);
        if (! $m?->published) {
            return;
        }
        foreach (StatusSubscriber::where('workspace_id', $m->workspace_id)->whereNotNull('confirmed_at')->cursor() as $s) {
            Notification::route('mail', $s->email)->notify(new StatusIncidentNotification($m->name.' outage', $resolved, $s->token('unsubscribe')));
        }
    }
}
