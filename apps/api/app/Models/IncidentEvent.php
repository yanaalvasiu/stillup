<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class IncidentEvent extends Model
{
    use HasUlids;

    protected $guarded = [];

    /** Null for automatic transitions (opened, and resolved by the evaluator). */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    protected function casts(): array
    {
        return ['started_at' => 'immutable_datetime', 'resolved_at' => 'immutable_datetime', 'acknowledged_at' => 'immutable_datetime', 'occurred_at' => 'immutable_datetime', 'effective_at' => 'immutable_datetime'];
    }
}
