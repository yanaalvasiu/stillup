<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['workspace_id', 'name', 'url', 'method', 'interval_seconds', 'timeout_ms', 'status_min', 'status_max', 'enabled', 'next_check_at'])]
class Monitor extends Model
{
    use HasUlids;

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'next_check_at' => 'immutable_datetime'];
    }
}
