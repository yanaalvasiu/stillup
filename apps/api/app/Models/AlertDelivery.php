<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AlertDelivery extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'next_attempt_at' => 'immutable_datetime', 'locked_until' => 'immutable_datetime',
            'sent_at' => 'immutable_datetime', 'failed_at' => 'immutable_datetime',
        ];
    }
}
