<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

class MonitorStateEvent extends Model
{
    use HasUlids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['started_at' => 'immutable_datetime', 'resolved_at' => 'immutable_datetime', 'acknowledged_at' => 'immutable_datetime', 'occurred_at' => 'immutable_datetime', 'effective_at' => 'immutable_datetime'];
    }
}
