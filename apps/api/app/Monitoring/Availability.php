<?php

namespace App\Monitoring;

use App\Models\Monitor;
use App\Models\MonitorCheck;
use App\Models\MonitorStateEvent;
use Carbon\CarbonImmutable;

/**
 * uptime = (known - downtime) / known. Only up/down observations count; each covers time until the
 * next one, at most 2x the interval. Everything else is unknown, except paused time, which is excluded.
 * No known time gives null, never 100%.
 * Uses the server-clamped time and scheduled runs only (confirmation retries are not samples).
 * shortcut: loads every check in the window, so it only works while raw checks exist (see Rollups::RAW_DAYS);
 * older windows must be read from monitor_rollups.
 */
class Availability
{
    public static function forMonitor(Monitor $m, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $cap = 2 * $m->interval_seconds;
        $obs = MonitorCheck::where('monitor_checks.monitor_id', $m->id)->whereIn('outcome', ['up', 'down'])
            ->join('check_runs', 'check_runs.id', '=', 'monitor_checks.check_run_id')->where('check_runs.purpose', 'scheduled')
            ->where('clamped_at', '>=', $from->subSeconds($cap))->where('clamped_at', '<=', $to)
            ->orderBy('clamped_at')->pluck('clamped_at')->map(fn ($t) => CarbonImmutable::instance($t)->getTimestamp())->all();
        $events = MonitorStateEvent::where('monitor_id', $m->id)->where('effective_at', '<=', $to)
            ->orderBy('effective_at')->orderBy('id')->get(['new_state', 'effective_at']);

        $down = $paused = [];
        $since = $pausedSince = null;
        foreach ($events as $e) {
            $t = $e->effective_at->getTimestamp();
            if ($e->new_state === 'paused' && $pausedSince === null) {
                $pausedSince = $t;
            } elseif ($e->new_state !== 'paused' && $pausedSince !== null) {
                $paused[] = [$pausedSince, $t];
                $pausedSince = null;
            }
            if ($e->new_state === 'down' && $since === null) {
                $since = $t;
            } elseif ($e->new_state !== 'down' && $since !== null) {
                $down[] = [$since, $t];
                $since = null;
            }
        }
        if ($since !== null) {
            $down[] = [$since, $to->getTimestamp()];
        }

        if ($pausedSince !== null) {
            $paused[] = [$pausedSince, $to->getTimestamp()];
        }

        return self::compute($obs, $cap, $down, $from->getTimestamp(), $to->getTimestamp(), $paused);
    }

    /** Pure core. $obs: sorted observation timestamps; $down and $excluded (paused): disjoint [start, end] intervals; all in unix seconds. */
    public static function compute(array $obs, int $cap, array $down, int $from, int $to, array $excluded = []): array
    {
        $overlap = fn (int $a, int $b) => array_sum(array_map(fn ($x) => max(0, min($b, $x[1]) - max($a, $x[0])), $excluded));
        $known = $downtime = 0;
        foreach ($obs as $i => $t) {
            $end = min($obs[$i + 1] ?? PHP_INT_MAX, $t + $cap);
            [$a, $b] = [max($t, $from), min($end, $to)];
            if ($b <= $a) {
                continue;
            }
            $known += $b - $a - $overlap($a, $b);
            foreach ($down as [$ds, $de]) {
                $downtime += max(0, min($b, $de) - max($a, $ds));
            }
        }
        $window = max(0, $to - $from) - $overlap($from, $to); // paused time is out of the window, not unknown

        return [
            'window_seconds' => $window, 'known_seconds' => $known, 'downtime_seconds' => $downtime,
            'unknown_seconds' => $window - $known,
            'coverage_pct' => $window ? round($known / $window * 100, 3) : null,
            'uptime_pct' => $known ? round(($known - $downtime) / $known * 100, 3) : null,
        ];
    }
}
