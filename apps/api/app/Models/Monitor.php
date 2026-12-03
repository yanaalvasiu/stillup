<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable(['workspace_id', 'name', 'url', 'method', 'interval_seconds', 'timeout_ms', 'status_min', 'status_max', 'enabled', 'next_check_at', 'failure_threshold', 'recovery_threshold', 'latency_threshold_ms', 'degraded_threshold', 'published', 'show_latency'])]
class Monitor extends Model
{
    use HasUlids;

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'next_check_at' => 'immutable_datetime', 'first_failure_at' => 'immutable_datetime', 'first_success_at' => 'immutable_datetime',
            'last_scheduled_at' => 'immutable_datetime', 'last_observed_at' => 'immutable_datetime',
        ];
    }

    public function checks(): HasMany
    {
        return $this->hasMany(MonitorCheck::class);
    }

    public function maintenanceWindows(): HasMany
    {
        return $this->hasMany(MaintenanceWindow::class);
    }

    public function latestCheck(): HasOne
    {
        return $this->hasOne(MonitorCheck::class)->latestOfMany('observed_at');
    }

    /** Stored state, except `unknown` when we have no recent up/down observation (a gap over 2x the interval). */
    public function effectiveState(CarbonImmutable $now): string
    {
        if (in_array($this->current_state, ['pending', 'paused'], true)) {
            return $this->current_state;
        }
        $stale = ! $this->last_observed_at || $this->last_observed_at->addSeconds(2 * $this->interval_seconds) < $now;

        return $stale ? 'unknown' : $this->current_state;
    }
}
