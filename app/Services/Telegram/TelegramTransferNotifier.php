<?php

declare(strict_types=1);

namespace App\Services\Telegram;

use Illuminate\Support\Facades\Http;
use RuntimeException;

final class TelegramTransferNotifier
{
    public function send(
        string $message,
        array $options = [],
        bool $retry = true,
    ): void {
        $token = config(
            'services.telegram.bot_token',
        );

        $chatId = config(
            'services.telegram.transfers_chat_id',
        );

        if (
            ! is_string($token)
            || $token === ''
        ) {
            throw new RuntimeException(
                'TELEGRAM_BOT_TOKEN is not configured.',
            );
        }

        if (
            $chatId === null
            || $chatId === ''
        ) {
            throw new RuntimeException(
                'TELEGRAM_TRANSFERS_CHAT_ID is not configured.',
            );
        }

        $response = Http::connectTimeout(3)->timeout(10)
            ->retry(
                $retry ? 3 : 1,
                500,
            )
            ->post(
                sprintf(
                    'https://api.telegram.org/bot%s/sendMessage',
                    $token,
                ),
                [
                    'chat_id' => $chatId,

                    'text' => $message,
                    ...$options,
                ],
            )
            ->throw();
        if ($response->json('ok') !== true) {
            throw new RuntimeException('Telegram rejected the message.');
        }
    }
}
