<?php

declare(strict_types=1);

namespace App\Services\Telegram;

use Illuminate\Validation\ValidationException;

/**
 * Verifies the initData string Telegram passes to a Mini App: HMAC-SHA256 of
 * the sorted fields with the key HMAC-SHA256("WebAppData", bot token). Only
 * a verified Telegram user id is ever trusted.
 */
final class TelegramInitData
{
    /** @return array{id: int, username: ?string, first_name: ?string, last_name: ?string, language_code: ?string, auth_date: int} */
    public function verify(string $initData): array
    {
        $token = (string) config('services.telegram.bot_token');
        parse_str($initData, $fields);
        $hash = $fields['hash'] ?? null;
        if ($token === '' || ! is_string($hash) || $hash === '' || strlen($initData) > 4096) {
            $this->fail();
        }
        unset($fields['hash']);
        ksort($fields);
        $check = implode("\n", array_map(fn (string $key, mixed $value): string => $key.'='.(is_string($value) ? $value : ''), array_keys($fields), $fields));
        $secret = hash_hmac('sha256', $token, 'WebAppData', true);
        if (! hash_equals(hash_hmac('sha256', $check, $secret), strtolower($hash))) {
            $this->fail();
        }

        $authDate = (int) ($fields['auth_date'] ?? 0);
        $ttl = max(60, (int) config('services.telegram.init_data_ttl'));
        if ($authDate <= 0 || $authDate > time() + 60 || time() - $authDate > $ttl) {
            $this->fail('telegramInitDataExpired');
        }

        $user = is_string($fields['user'] ?? null) ? json_decode($fields['user'], true) : null;
        if (! is_array($user) || ! is_int($user['id'] ?? null) || $user['id'] <= 0 || ($user['is_bot'] ?? false)) {
            $this->fail();
        }

        $string = fn (string $key): ?string => is_string($user[$key] ?? null) && $user[$key] !== '' ? mb_substr($user[$key], 0, 255) : null;

        return [
            'id' => $user['id'],
            'username' => $string('username'),
            'first_name' => $string('first_name'),
            'last_name' => $string('last_name'),
            'language_code' => $string('language_code'),
            'auth_date' => $authDate,
        ];
    }

    private function fail(string $key = 'telegramInitDataInvalid'): never
    {
        throw ValidationException::withMessages(['init_data' => __('miti.'.$key)]);
    }
}
