<?php

namespace App\Monitoring;

use App\Models\Monitor;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Hourly rows come from Availability over that hour; daily rows are the SUM of their hourly rows, so they
 * stay right after raw checks are pruned. Buckets are UTC.
 */
class Rollups
{
    /** Recomputed on every run, which is how late results are picked up. Late results are accepted for at most
     *  timeout + MARGIN seconds and state events are backdated by about (failure_threshold - 1) x interval (10 min by default). */
    public const TRAIL_HOURS = 3;

    public const RAW_DAYS = 30;

    public const HOURLY_DAYS = 90;

    public const DAILY_DAYS = 730;

    /** shortcut: one monitor at a time, a few queries per hour, and forMonitor loads all of a monitor's state events;
     *  batch it if a deployment has thousands of monitors or years of history. */
    public function run(CarbonImmutable $now): void
    {
        $end = $now->utc()->startOfHour(); // complete hours only
        foreach (Monitor::cursor() as $m) {
            $last = DB::table('monitor_rollups')->where('monitor_id', $m->id)->where('period', 'hour')->max('bucket_start');
            $first = $this->firstCheck($m)?->utc()->startOfHour();
            if ($first === null) {
                continue;
            }
            $start = $last ? CarbonImmutable::parse($last)->utc()->subHours(self::TRAIL_HOURS)->max($first) : $first;
            for ($h = $start; $h < $end; $h = $h->addHour()) {
                $this->hour($m, $h);
            }
            for ($d = $start->startOfDay(); $d->addDay() <= $end; $d = $d->addDay()) {
                $this->day($m, $d);
            }
        }
    }

    public function prune(CarbonImmutable $now): void
    {
        // Only runs older than the retention AND than the rolled-up watermark minus the recompute window, so a
        // recompute never sees a half-deleted hour. Whole check_runs go, their checks cascade.
        do {
            $ids = array_column(DB::select("select r.id from check_runs r where r.status in ('completed','expired')
                and r.scheduled_at < ? and r.scheduled_at < (select max(bucket_start) from monitor_rollups w where w.monitor_id = r.monitor_id and w.period = 'hour') - interval ? hour limit 5000",
                [$now->subDays(self::RAW_DAYS), self::TRAIL_HOURS + 1]), 'id');
            DB::table('check_runs')->whereIn('id', $ids)->delete();
        } while ($ids);

        // Hourly rows go only where their day is already summed.
        DB::delete("delete h from monitor_rollups h join monitor_rollups d on d.monitor_id = h.monitor_id
            and d.period = 'day' and d.bucket_start <= h.bucket_start and d.bucket_start + interval 1 day > h.bucket_start
            where h.period = 'hour' and h.bucket_start < ?", [$now->subDays(self::HOURLY_DAYS)]);
        DB::table('monitor_rollups')->where('period', 'day')->where('bucket_start', '<', $now->subDays(self::DAILY_DAYS))->delete();
    }

    private function firstCheck(Monitor $m): ?CarbonImmutable
    {
        $t = DB::table('monitor_checks')->where('monitor_id', $m->id)->min('clamped_at');

        return $t ? CarbonImmutable::parse($t) : null;
    }

    private function hour(Monitor $m, CarbonImmutable $a): void
    {
        $b = $a->addHour();
        $r = Availability::forMonitor($m, $a, $b);
        $c = DB::table('monitor_checks')->join('check_runs', 'check_runs.id', '=', 'monitor_checks.check_run_id')
            ->where('monitor_checks.monitor_id', $m->id)->where('check_runs.purpose', 'scheduled')
            ->where('clamped_at', '>=', $a)->where('clamped_at', '<', $b)
            ->selectRaw("coalesce(sum(outcome = 'up'), 0) as up, coalesce(sum(outcome = 'down'), 0) as down,
                coalesce(sum(outcome = 'unknown'), 0) as unknown, coalesce(sum(case when outcome = 'up' then total_ms end), 0) as sum_ms,
                max(case when outcome = 'up' then total_ms end) as max_ms")->first();

        DB::table('monitor_rollups')->upsert([[
            'monitor_id' => $m->id, 'period' => 'hour', 'bucket_start' => $a, 'window_seconds' => $r['window_seconds'],
            'known_seconds' => $r['known_seconds'], 'downtime_seconds' => $r['downtime_seconds'],
            'checks_up' => $c->up, 'checks_down' => $c->down, 'checks_unknown' => $c->unknown,
            'latency_sum_ms' => $c->sum_ms, 'latency_max_ms' => $c->max_ms, 'computed_at' => CarbonImmutable::now(),
        ]], ['monitor_id', 'period', 'bucket_start'], ['window_seconds', 'known_seconds', 'downtime_seconds', 'checks_up', 'checks_down', 'checks_unknown', 'latency_sum_ms', 'latency_max_ms', 'computed_at']);
    }

    private function day(Monitor $m, CarbonImmutable $d): void
    {
        $s = DB::table('monitor_rollups')->where('monitor_id', $m->id)->where('period', 'hour')
            ->where('bucket_start', '>=', $d)->where('bucket_start', '<', $d->addDay())
            ->selectRaw('count(*) as n, sum(window_seconds) as w, sum(known_seconds) as k, sum(downtime_seconds) as dt, sum(checks_up) as u, sum(checks_down) as dn,
                sum(checks_unknown) as un, sum(latency_sum_ms) as ls, max(latency_max_ms) as lm')->first();
        if (! $s->n) {
            return;
        }
        DB::table('monitor_rollups')->upsert([[
            'monitor_id' => $m->id, 'period' => 'day', 'bucket_start' => $d, 'window_seconds' => $s->w, 'known_seconds' => $s->k,
            'downtime_seconds' => $s->dt, 'checks_up' => $s->u, 'checks_down' => $s->dn, 'checks_unknown' => $s->un,
            'latency_sum_ms' => $s->ls, 'latency_max_ms' => $s->lm, 'computed_at' => CarbonImmutable::now(),
        ]], ['monitor_id', 'period', 'bucket_start'], ['window_seconds', 'known_seconds', 'downtime_seconds', 'checks_up', 'checks_down', 'checks_unknown', 'latency_sum_ms', 'latency_max_ms', 'computed_at']);
    }
}
