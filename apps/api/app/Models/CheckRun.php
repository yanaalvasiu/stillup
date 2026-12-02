<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CheckRun extends Model
{
    use HasUlids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['scheduled_at' => 'immutable_datetime', 'deadline_at' => 'immutable_datetime', 'lease_expires_at' => 'immutable_datetime'];
    }

    public function monitor(): BelongsTo
    {
        return $this->belongsTo(Monitor::class);
    }
}
