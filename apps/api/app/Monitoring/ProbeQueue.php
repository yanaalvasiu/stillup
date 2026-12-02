<?php

namespace App\Monitoring;

use App\Models\CheckRun;
use App\Models\MonitorCheck;
use App\Models\Probe;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class ProbeQueue
{
    /**
     * Hand out up to $max runs. Each handout bumps `attempt` and sets a lease; an expired lease
     * before the deadline is handed out again with attempt+1.
     * shortcut: the lease is global (one local probe sees every workspace), scope it for v2 remote probes.
     */
    public function lease(Probe $probe, int $max, CarbonImmutable $now): array
    {
        return DB::transaction(function () use ($probe, $max, $now) {
            $runs = CheckRun::with('monitor')
                ->where(fn ($q) => $q->where('status', 'queued')
                    ->orWhere(fn ($q) => $q->where('status', 'leased')->where('lease_expires_at', '<', $now)))
                ->where('scheduled_at', '<=', $now) // retry runs are future-dated
                ->where('deadline_at', '>', $now)
                ->orderBy('scheduled_at')->limit($max)->lock('for update skip locked')->get();

            return $runs->map(function (CheckRun $run) use ($probe, $now) {
                $m = $run->monitor;
                $run->update([
                    'status' => 'leased',
                    'probe_id' => $probe->id,
                    'attempt' => $run->attempt + 1,
                    'lease_expires_at' => $now->addSeconds($m->timeout_ms / 1000 + Scheduler::MARGIN),
                ]);

                return [
                    'run_id' => $run->id,
                    'attempt' => $run->attempt,
                    'url' => $m->url,
                    'method' => $m->method,
                    'timeout_ms' => $m->timeout_ms,
                    'status_min' => $m->status_min,
                    'status_max' => $m->status_max,
                    'lease_expires_at' => $run->lease_expires_at->toIso8601ZuluString(),
                ];
            })->all();
        });
    }

    /**
     * @return 'recorded'|'conflict'|'missing'
     *                                         missing: unknown run or leased to another probe (indistinguishable on purpose);
     *                                         conflict: duplicate, stale attempt or expired lease. The probe treats both as delivered.
     */
    public function record(Probe $probe, array $d, CarbonImmutable $now): string
    {
        return DB::transaction(function () use ($probe, $d, $now) {
            $run = CheckRun::whereKey($d['run_id'])->lock('for update')->first();
            if (! $run || $run->probe_id !== $probe->id) {
                return 'missing';
            }
            if ($run->status !== 'leased' || $run->attempt !== $d['attempt'] || $run->lease_expires_at < $now) {
                return 'conflict';
            }
            // Server-clamped time: the probe's clock can only place a result between its slot and now.
            $clamped = CarbonImmutable::parse($d['observed_at'])->max($run->scheduled_at)->min($now);
            $check = MonitorCheck::create([
                ...collect($d)->except('run_id')->all(),
                'clamped_at' => $clamped,
                'check_run_id' => $run->id,
                'monitor_id' => $run->monitor_id,
                'probe_id' => $probe->id,
            ]);
            $run->update(['status' => 'completed']);
            app(Evaluator::class)->apply($run, $check, $now); // same transaction: lock order is run, then monitor

            return 'recorded';
        });
    }
}
