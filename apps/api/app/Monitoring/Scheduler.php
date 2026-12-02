<?php

namespace App\Monitoring;

use App\Models\CheckRun;
use App\Models\Monitor;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Scheduler
{
    /** Extra seconds beyond a check's timeout for lease and delivery. */
    public const MARGIN = 15;

    /** Room for one lease plus one re-lease after a lost one. */
    public static function deadline(CarbonImmutable $from, int $timeoutMs): CarbonImmutable
    {
        return $from->addSeconds(2 * ($timeoutMs / 1000 + self::MARGIN));
    }

    public function tick(?CarbonImmutable $now = null): void
    {
        $now ??= CarbonImmutable::now();
        $this->dispatchDue($now);
        $this->expireOverdue($now);
    }

    /**
     * Queue one run per due monitor. Rows are claimed with SKIP LOCKED so several schedulers never
     * double-dispatch. Missed slots are skipped: only the latest slot <= now is queued.
     * shortcut: no jitter or per-workspace fairness, add when load needs it.
     */
    public function dispatchDue(CarbonImmutable $now, int $batch = 100): int
    {
        return DB::transaction(function () use ($now, $batch) {
            $due = Monitor::where('enabled', true)->where('next_check_at', '<=', $now)
                ->orderBy('next_check_at')->limit($batch)->lock('for update skip locked')->get();

            foreach ($due as $m) {
                $next = $m->next_check_at->getTimestamp();
                $slot = $next + intdiv($now->getTimestamp() - $next, $m->interval_seconds) * $m->interval_seconds;
                CheckRun::insertOrIgnore([
                    'id' => (string) Str::ulid(),
                    'monitor_id' => $m->id,
                    'scheduled_at' => CarbonImmutable::createFromTimestampUTC($slot),
                    'revision' => $m->revision,
                    'deadline_at' => self::deadline($now, $m->timeout_ms),
                    'status' => 'queued',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $m->update(['next_check_at' => CarbonImmutable::createFromTimestampUTC($slot + $m->interval_seconds)]);
            }

            return $due->count();
        });
    }

    /** Past the deadline with no live lease: give up. No check row is written, so the run reads as unknown. */
    public function expireOverdue(CarbonImmutable $now): int
    {
        return CheckRun::whereIn('status', ['queued', 'leased'])->where('deadline_at', '<', $now)
            ->where(fn ($q) => $q->whereNull('lease_expires_at')->orWhere('lease_expires_at', '<', $now))
            ->update(['status' => 'expired', 'updated_at' => $now]);
    }
}
