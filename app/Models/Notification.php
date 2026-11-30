<?php

declare(strict_types=1);

namespace App\Models;

use App\Jobs\SendNotificationToTelegram;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class Notification extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected static function booted(): void
    {
        // Every in-app notification is also sent by the bot, once the row is committed.
        self::created(static function (self $notification): void {
            SendNotificationToTelegram::dispatch($notification->id)->afterCommit();
        });
    }

    protected function casts(): array
    {
        return [
            'data' => 'array',
            'read_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(
            User::class,
        );
    }
}
