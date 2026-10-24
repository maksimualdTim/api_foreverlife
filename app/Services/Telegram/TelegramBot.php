<?php

declare(strict_types=1);

namespace App\Services\Telegram;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

final class TelegramBot
{
    /**
     * @param  array<string, mixed>  $parameters
     * @param  array{field: string, path: string, name: string}|null  $file  Sent as multipart (sendPhoto/sendVideo/sendDocument).
     * @return mixed The Bot API `result`.
     */
    public function call(string $method, array $parameters = [], ?array $file = null, ?string $token = null): mixed
    {
        $token ??= (string) config('services.telegram.bot_token');
        if ($token === '') {
            throw new RuntimeException('Telegram bot token is not configured.');
        }

        try {
            $request = Http::connectTimeout(3)->timeout($file === null ? 10 : 120);
            if ($file === null) {
                $response = $request->post('https://api.telegram.org/bot'.$token.'/'.$method, $parameters);
            } else {
                $stream = fopen($file['path'], 'rb');
                $request = $request->attach($file['field'], $stream, $file['name']);
                $fields = array_map(fn (mixed $value): string => is_array($value) ? (string) json_encode($value) : (string) $value, $parameters);
                $response = $request->post('https://api.telegram.org/bot'.$token.'/'.$method, $fields);
            }
        } catch (ConnectionException) {
            throw new TelegramApiException('Telegram is temporarily unavailable.');
        }

        if (! $response->successful() || $response->json('ok') !== true) {
            throw new TelegramApiException(
                'Telegram rejected the request.',
                is_int($response->json('error_code')) ? $response->json('error_code') : $response->status(),
                is_string($response->json('description')) ? $response->json('description') : null,
                is_int($response->json('parameters.retry_after')) ? $response->json('parameters.retry_after') : null,
            );
        }

        return $response->json('result');
    }

    /** @param array<string, mixed> $options */
    public function sendMessage(int $chatId, string $text, array $options = []): void
    {
        $this->call('sendMessage', ['chat_id' => $chatId, 'text' => $text, ...$options]);
    }

    public function link(string $token): string
    {
        return $this->startLink($token);
    }

    /** t.me link to the bot, optionally with a /start payload. */
    public function startLink(?string $payload = null): string
    {
        $username = trim((string) config('services.telegram.bot_username'), '@ ');
        if ($username === '') {
            throw new RuntimeException('Telegram bot username is not configured.');
        }

        return 'https://t.me/'.$username.($payload === null ? '' : '?start='.$payload);
    }

    /** Inline keyboard that opens the cabinet as a Mini App, or null when no Mini App URL is configured. */
    public function cabinetKeyboard(string $label): ?array
    {
        $url = (string) config('services.telegram.mini_app_url');
        if (! str_starts_with($url, 'https://')) {
            return null;
        }

        return ['inline_keyboard' => [[['text' => $label, 'web_app' => ['url' => $url]]]]];
    }
}
