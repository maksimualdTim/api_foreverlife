<?php

declare(strict_types=1);

namespace App\Services\Telegram;

use App\Models\TelegramSubscriber;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Who started the unified bot, and whether the bot may still write to them. */
final class TelegramSubscribers
{
    /** @param array{id: int, username?: ?string, first_name?: ?string, last_name?: ?string, language_code?: ?string} $from */
    public function started(array $from, ?User $user = null): TelegramSubscriber
    {
        $now = now();
        $attributes = [
            'chat_id' => $from['id'],
            'username' => $from['username'] ?? null,
            'first_name' => $from['first_name'] ?? null,
            'last_name' => $from['last_name'] ?? null,
            'language_code' => $from['language_code'] ?? null,
            'is_active' => true,
            // Former MITI-bot subscribers become ordinary ones once they start this bot.
            'source' => 'bot',
            'blocked_at' => null,
            'last_started_at' => $now,
        ];

        return DB::transaction(function () use ($from, $attributes, $user, $now): TelegramSubscriber {
            $subscriber = TelegramSubscriber::query()->lockForUpdate()->firstWhere('telegram_user_id', $from['id'])
                ?? new TelegramSubscriber(['telegram_user_id' => $from['id'], 'source' => 'bot', 'started_at' => $now]);
            $subscriber->fill($attributes);
            $subscriber->started_at ??= $now;
            $linked = $user ?? User::query()->where('telegram_user_id', $from['id'])->first();
            if ($linked !== null) {
                $subscriber->user_id = $linked->id;
            }
            $subscriber->save();

            return $subscriber;
        });
    }

    public function blocked(int $telegramUserId): void
    {
        TelegramSubscriber::query()->where('telegram_user_id', $telegramUserId)
            ->update(['is_active' => false, 'blocked_at' => now(), 'updated_at' => now()]);
    }
}
