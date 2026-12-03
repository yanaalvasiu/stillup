<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['workspace_id', 'email', 'confirmed_at'])]
class StatusSubscriber extends Model
{
    use HasUlids;

    protected function casts(): array
    {
        return ['confirmed_at' => 'immutable_datetime'];
    }

    /** Stateless link token "id.signature": nothing secret is stored, and each purpose has its own signature. */
    public function token(string $purpose): string
    {
        return $this->id.'.'.hash_hmac('sha256', $purpose.':'.$this->id, config('app.key'));
    }

    public static function fromToken(string $token, string $purpose): ?self
    {
        [$id, $sig] = array_pad(explode('.', $token, 2), 2, '');
        $s = static::find($id);

        return $s && hash_equals(hash_hmac('sha256', $purpose.':'.$s->id, config('app.key')), $sig) ? $s : null;
    }
}
