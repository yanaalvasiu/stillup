<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['workspace_id', 'type', 'name', 'config'])]
class AlertChannel extends Model
{
    use HasUlids;

    protected function casts(): array
    {
        return ['config' => 'encrypted:array'];
    }
}
