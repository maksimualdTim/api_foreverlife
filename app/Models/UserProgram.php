<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A program (Start, Pro or Elite, stored as A, B and C) a user activated, running from its own activation date until it expires.
 */
final class UserProgram extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['activated_at' => 'immutable_datetime', 'expires_at' => 'immutable_datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
