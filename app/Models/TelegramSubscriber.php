<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A private chat with the unified bot: who started it and whether we can
 * still write to it. Broadcasts go to every active subscriber.
 */
final class TelegramSubscriber extends Model
{
    protected $fillable = [
        'telegram_user_id', 'chat_id', 'user_id', 'username', 'first_name', 'last_name', 'language_code', 'source',
        'is_active', 'started_at', 'last_started_at', 'blocked_at', 'legacy_id',
    ];

    protected function casts(): array
    {
        return [
            'telegram_user_id' => 'integer',
            'chat_id' => 'integer',
            'is_active' => 'boolean',
            'started_at' => 'immutable_datetime',
            'last_started_at' => 'immutable_datetime',
            'blocked_at' => 'immutable_datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
