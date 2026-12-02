<?php

namespace App\Http\Controllers;

use App\Models\Incident;
use App\Models\Monitor;
use App\Models\Workspace;
use App\Monitoring\Availability;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * Public, so it is a whitelist: a component is only name, current state, 90-day uptime and, per UTC day, a status, uptime and downtime seconds;
 * an incident is only a title, a status and a start time. Nothing else (URL, method, ids, errors, latency, actors,
 * comments) leaves this class.
 */
class StatusController extends Controller
{
    public const DAYS = 90;

    /** An unknown workspace and one with nothing published look the same. */
    public function show(Workspace $workspace): JsonResponse
    {
        $monitors = $workspace->monitors()->where('published', true)->orderBy('name')->orderBy('id')->get();
        abort_if($monitors->isEmpty(), 404);
        $now = CarbonImmutable::now()->utc();

        $incidents = Incident::whereIn('monitor_id', $monitors->pluck('id'))->where('condition', 'down')->where('status', '<>', 'resolved')
            ->orderBy('started_at')->orderBy('id')->get();

        return response()->json(['data' => [
            'components' => $monitors->map(fn (Monitor $m) => $this->component($m, $now))->all(),
            'incidents' => $incidents->map(fn (Incident $i) => [
                'title' => $monitors->firstWhere('id', $i->monitor_id)->name.' outage',
                'status' => $i->status === 'open' ? 'investigating' : 'acknowledged',
                'started_at' => $i->started_at->utc()->toIso8601ZuluString(),
            ])->all(),
        ]]);
    }

    private function component(Monitor $m, CarbonImmutable $now): array
    {
        $today = $now->startOfDay();
        $first = $today->subDays(self::DAYS - 1);
        $rows = DB::table('monitor_rollups')->where('monitor_id', $m->id)->where('period', 'day')
            ->where('bucket_start', '>=', $first)->where('bucket_start', '<', $today)->get()
            ->keyBy(fn ($r) => CarbonImmutable::parse($r->bucket_start)->utc()->toDateString());

        // Past days come from rollups; today (no daily row yet) from the raw checks.
        $t = Availability::forMonitor($m, $today, $now);
        $days = [];
        $known = $down = 0;
        for ($d = $first; $d <= $today; $d = $d->addDay()) {
            $r = $rows[$d->toDateString()] ?? null;
            [$k, $dt] = $d == $today ? [$t['known_seconds'], $t['downtime_seconds']] : [$r->known_seconds ?? 0, $r->downtime_seconds ?? 0];
            $known += $k;
            $down += $dt;
            $days[] = [
                'date' => $d->toDateString(), 'status' => $k === 0 ? 'unknown' : ($dt > 0 ? 'down' : 'ok'),
                'uptime_pct' => $k ? round(($k - $dt) / $k * 100, 3) : null, 'downtime_seconds' => $dt,
            ];
        }

        return [
            'name' => $m->name,
            'state' => match ($m->effectiveState($now)) {
                'up', 'suspect' => 'ok', 'degraded' => 'degraded', 'down', 'recovering' => 'down', default => 'unknown',
            },
            'uptime_pct' => $known ? round(($known - $down) / $known * 100, 3) : null,
            'days' => $days,
        ];
    }
}
