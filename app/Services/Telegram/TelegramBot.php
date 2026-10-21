<?php

declare(strict_types=1);

namespace App\Services\Telegram;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

final class TelegramBot
{
    /** @param array<string, mixed> $parameters */
    public function call(string $method, array $parameters = []): void
    {
        $token = (string) config('services.telegram.bot_token');
        if ($token === '') {
            throw new RuntimeException('Telegram bot token is not configured.');
        }

        try {
            $response = Http::connectTimeout(3)->timeout(10)
                ->post('https://api.telegram.org/bot'.$token.'/'.$method, $parameters);
        } catch (ConnectionException) {
            throw new RuntimeException('Telegram is temporarily unavailable.');
        }

        if (! $response->successful() || $response->json('ok') !== true) {
            throw new RuntimeException('Telegram rejected the request.');
        }
    }

    /** @param array<string, mixed> $options */
    public function sendMessage(int $chatId, string $text, array $options = []): void
    {
        $this->call('sendMessage', ['chat_id' => $chatId, 'text' => $text, ...$options]);
    }

    public function link(string $token): string
    {
        $username = trim((string) config('services.telegram.bot_username'), '@ ');
        if ($username === '') {
            throw new RuntimeException('Telegram bot username is not configured.');
        }

        return 'https://t.me/'.$username.'?start='.$token;
    }
}
