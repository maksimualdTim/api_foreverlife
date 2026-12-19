<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A free top-up of an administrator's own balance, waiting for or confirmed with a Telegram code. */
final class AdminTopUp extends Model
{
    protected $guarded = [];

    protected $hidden = ['otp_hash'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'attempts' => 'integer', 'expires_at' => 'immutable_datetime', 'confirmed_at' => 'immutable_datetime', 'revoked_at' => 'immutable_datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function getRouteKeyName(): string
    {
        return 'public_id';
    }
}
