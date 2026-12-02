<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

#[Fillable(['name', 'region'])]
class Probe extends Model
{
    use HasUlids;

    protected function casts(): array
    {
        return ['last_seen_at' => 'immutable_datetime'];
    }

    /** Creates a probe and returns [probe, plaintext token]. Only the hash is stored. */
    public static function issue(string $name, string $region = 'local'): array
    {
        $token = 'stp_'.Str::random(48);
        $probe = new static(['name' => $name, 'region' => $region]);
        $probe->token_hash = hash('sha256', $token);
        $probe->save();

        return [$probe, $token];
    }
}
