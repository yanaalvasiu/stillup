<?php

namespace App\Http\Controllers;

use App\Models\Incident;
use App\Models\MaintenanceWindow;
use App\Models\Monitor;
use App\Models\Workspace;
use App\Monitoring\Availability;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Public, so it is a whitelist: a component is only name, current state, uptime over the range and, per UTC hour or day, a status (ok, degraded, down, maintenance, unknown), uptime and downtime seconds;
 * with `show_latency` on, also the bucket's average response time in whole ms (never raw timings or per-check data);
 * an incident is only a title, a status and a start time; a past one a title and its start and end. Nothing else (URL, method, ids, errors, raw latency, actors,
 * comments) leaves this class.
 */
class StatusController extends Controller
{
    /** range => [period, bucket count]. Hourly rollups are kept 90 days, so every range is covered. */
    public const RANGES = ['24h' => ['hour', 24], '7d' => ['hour', 168], '30d' => ['day', 30], '90d' => ['day', 90]];

    /** An unknown workspace and one with nothing published look the same. */
    public function show(Request $request, Workspace $workspace): JsonResponse
    {
        $range = $request->query('range', '90d');
        if (! is_string($range) || ! isset(self::RANGES[$range])) {
            throw ValidationException::withMessages(['range' => ['range must be 24h, 7d, 30d or 90d.']]);
        }
        $monitors = $workspace->monitors()->where('published', true)->orderBy('name')->orderBy('id')->get();
        abort_if($monitors->isEmpty(), 404);
        $now = CarbonImmutable::now()->utc();

        [$incidents, $past] = $this->incidents($monitors, $now);

        return response()->json(['data' => [
            'range' => $range,
            'last_checked_at' => $monitors->max('last_observed_at')?->utc()->toIso8601ZuluString(),
            'components' => $monitors->map(fn (Monitor $m) => $this->component($m, $now, ...self::RANGES[$range]))->all(),
            'incidents' => $incidents->map(fn (Incident $i) => [
                'title' => $monitors->firstWhere('id', $i->monitor_id)->name.' outage',
                'status' => $i->status === 'open' ? 'investigating' : 'acknowledged',
                'started_at' => $i->started_at->utc()->toIso8601ZuluString(),
            ])->all(),
            'history' => $past->map(fn (Incident $i) => [
                'title' => $monitors->firstWhere('id', $i->monitor_id)->name.' outage',
                'started_at' => $i->started_at->utc()->toIso8601ZuluString(),
                'resolved_at' => $i->resolved_at->utc()->toIso8601ZuluString(),
            ])->all(),
        ]]);
    }

    /** Public Atom feed of the same incidents the page lists, so it exposes nothing more. Entry ids are salted hashes, not internal ids. */
    public function feed(Workspace $workspace): Response
    {
        $monitors = $workspace->monitors()->where('published', true)->orderBy('name')->orderBy('id')->get();
        abort_if($monitors->isEmpty(), 404);
        [$active, $past] = $this->incidents($monitors, CarbonImmutable::now()->utc());

        $entries = $active->map(fn (Incident $i) => [$i, false])->concat($past->map(fn (Incident $i) => [$i, true]))
            ->map(function ($p) use ($monitors) {
                [$i, $resolved] = $p;
                $title = $monitors->firstWhere('id', $i->monitor_id)->name.' outage';
                $at = ($resolved ? $i->resolved_at : $i->started_at)->utc();

                return ['id' => 'urn:stillup:'.hash_hmac('sha256', $i->id.($resolved ? ':resolved' : ':open'), config('app.key')),
                    'title' => ($resolved ? 'Resolved: ' : 'Investigating: ').$title, 'updated' => $at->toIso8601ZuluString(),
                    'summary' => $resolved ? "{$title} is resolved." : "We are investigating: {$title}."];
            })->sortByDesc('updated')->values();

        $page = config('app.frontend_url').'/status/'.$workspace->id;
        $e = fn (string $s) => htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $xml = '<?xml version="1.0" encoding="utf-8"?>'."\n".'<feed xmlns="http://www.w3.org/2005/Atom">'
            .'<title>'.$e($workspace->name.' status').'</title><id>urn:stillup:'.$e($workspace->id).'</id>'
            .'<updated>'.($entries->first()['updated'] ?? CarbonImmutable::now()->utc()->toIso8601ZuluString()).'</updated>'
            .'<link rel="alternate" href="'.$e($page).'"/><link rel="self" href="'.$e(url("/api/v1/status/{$workspace->id}/feed")).'"/>';
        foreach ($entries as $x) {
            $xml .= '<entry><id>'.$e($x['id']).'</id><title>'.$e($x['title']).'</title><updated>'.$x['updated'].'</updated>'
                .'<link rel="alternate" href="'.$e($page).'"/><summary>'.$e($x['summary']).'</summary></entry>';
        }

        return response($xml.'</feed>', 200, ['Content-Type' => 'application/atom+xml; charset=utf-8']);
    }

    /** @return array{0: Collection, 1: Collection} active down incidents, then outages resolved in the last 90 days (newest first, max 20). */
    private function incidents(Collection $monitors, CarbonImmutable $now): array
    {
        $ids = $monitors->pluck('id');

        return [
            Incident::whereIn('monitor_id', $ids)->where('condition', 'down')->where('status', '<>', 'resolved')->orderBy('started_at')->orderBy('id')->get(),
            Incident::whereIn('monitor_id', $ids)->where('condition', 'down')->where('status', 'resolved')
                ->where('resolved_at', '>=', $now->subDays(90))->orderByDesc('resolved_at')->orderByDesc('id')->limit(20)->get(),
        ];
    }

    private function component(Monitor $m, CarbonImmutable $now, string $period, int $count): array
    {
        $hourly = $period === 'hour';
        $current = $hourly ? $now->startOfHour() : $now->startOfDay();
        $step = fn (CarbonImmutable $t, int $n) => $hourly ? $t->addHours($n) : $t->addDays($n);
        $first = $step($current, -($count - 1));
        $rows = DB::table('monitor_rollups')->where('monitor_id', $m->id)->where('period', $period)
            ->where('bucket_start', '>=', $first)->where('bucket_start', '<', $current)->get()
            ->keyBy(fn ($r) => CarbonImmutable::parse($r->bucket_start)->utc()->toIso8601ZuluString());

        // Past buckets come from rollups; the current one (no row yet) from the raw checks. Rollups run every few minutes, so for hours
        // the one before it may not have a row yet either.
        $known = $down = 0;
        $buckets = [];
        $windows = MaintenanceWindow::where('monitor_id', $m->id)->where('starts_at', '<', $now)->where('ends_at', '>', $first)->get(['starts_at', 'ends_at']);
        $inWindow = fn (CarbonImmutable $a, CarbonImmutable $z) => $windows->contains(fn ($w) => $w->starts_at < $z && $w->ends_at > $a);
        for ($b = $first; $b <= $current; $b = $step($b, 1)) {
            $r = $rows[$b->toIso8601ZuluString()] ?? null;
            $raw = $b == $current || ($hourly && $b == $step($current, -1) && ! $r);
            $t = $raw ? Availability::forMonitor($m, $b, $b == $current ? $now : $step($b, 1)) : null;
            [$k, $dt] = $raw ? [$t['known_seconds'], $t['downtime_seconds']] : [$r->known_seconds ?? 0, $r->downtime_seconds ?? 0];
            if ($m->show_latency) {
                $latency = $raw ? $this->liveLatency($m, $b, $b == $current ? $now : $step($b, 1)) : ($r && $r->checks_up ? (int) round($r->latency_sum_ms / $r->checks_up) : null);
            }
            $known += $k;
            $down += $dt;
            // A bucket with no known time that overlaps maintenance is maintenance, not missing data.
            $status = $k === 0 ? ($inWindow($b, $step($b, 1)) ? 'maintenance' : 'unknown') : ($dt > 0 ? 'down' : 'ok');
            $buckets[] = [
                'start' => $hourly ? $b->toIso8601ZuluString() : $b->toDateString(), 'status' => $status,
                'uptime_pct' => $k ? round(($k - $dt) / $k * 100, 3) : null, 'downtime_seconds' => $dt,
            ] + ($m->show_latency ? ['latency_ms' => $latency] : []);
        }

        return [
            'name' => $m->name,
            'state' => $windows->contains(fn ($w) => $w->starts_at <= $now && $w->ends_at > $now) ? 'maintenance' : match ($m->effectiveState($now)) {
                'up', 'suspect' => 'ok', 'degraded' => 'degraded', 'down', 'recovering' => 'down', default => 'unknown',
            },
            'uptime_pct' => $known ? round(($known - $down) / $known * 100, 3) : null,
            'buckets' => $buckets,
        ];
    }

    /** Average total_ms of passing scheduled checks in [$a, $b), for buckets that have no rollup row yet. */
    private function liveLatency(Monitor $m, CarbonImmutable $a, CarbonImmutable $b): ?int
    {
        $avg = DB::table('monitor_checks')->join('check_runs', 'check_runs.id', '=', 'monitor_checks.check_run_id')
            ->where('monitor_checks.monitor_id', $m->id)->where('check_runs.purpose', 'scheduled')->where('outcome', 'up')
            ->where('clamped_at', '>=', $a)->where('clamped_at', '<', $b)->avg('total_ms');

        return $avg === null ? null : (int) round($avg);
    }
}
