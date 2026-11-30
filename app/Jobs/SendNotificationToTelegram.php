<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Notification;
use App\Models\TelegramSubscriber;
use App\Services\Telegram\TelegramApiException;
use App\Services\Telegram\TelegramBot;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Repeats an in-app notification (a received transfer, a credited bonus, …)
 * as a private bot message to the Telegram account linked to the user. The
 * bot may write first because Telegram Login asks for `telegram:bot_access`;
 * people who declined it or blocked the bot are skipped silently.
 */
final class SendNotificationToTelegram implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public function __construct(public readonly int $notificationId) {}

    /** @return list<int> */
    public function backoff(): array
    {
        return [10, 30, 120, 300];
    }

    public function handle(TelegramBot $bot): void
    {
        if ((string) config('services.telegram.bot_token') === '') {
            return;
        }
        $notification = Notification::query()->with('user')->find($this->notificationId);
        $chatId = $notification?->user?->telegram_user_id;
        if ($notification === null || $chatId === null) {
            return;
        }

        $locale = (string) ($notification->user->locale ?: config('app.locale'));
        $keyboard = $bot->cabinetKeyboard(__('miti.botOpenCabinet', [], $locale));
        $text = '🔔 <b>'.e((string) $notification->title).'</b>';
        if (trim((string) $notification->message) !== '') {
            $text .= "\n\n".e((string) $notification->message);
        }

        try {
            $bot->sendMessage((int) $chatId, $text, ['parse_mode' => 'HTML', ...($keyboard === null ? [] : ['reply_markup' => $keyboard])]);
        } catch (TelegramApiException $exception) {
            if ($exception->recipientUnreachable()) {
                TelegramSubscriber::query()->where('telegram_user_id', $chatId)->where('is_active', true)
                    ->update(['is_active' => false, 'blocked_at' => now(), 'updated_at' => now()]);

                return;
            }
            if ($exception->isRateLimited()) {
                $this->release($exception->retryAfter ?? 5);

                return;
            }
            throw $exception;
        }
    }
}
