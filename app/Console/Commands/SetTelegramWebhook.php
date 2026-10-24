<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Telegram\TelegramBot;
use Illuminate\Console\Command;
use RuntimeException;

final class SetTelegramWebhook extends Command
{
    protected $signature = 'telegram:webhook:set {url? : Public HTTPS webhook URL; defaults to the application webhook route}';

    protected $description = 'Set the Telegram bot webhook with the configured secret';

    public function handle(TelegramBot $bot): int
    {
        $url = $this->argument('url') ?? route('api.telegram.webhook');
        $secret = (string) config('services.telegram.webhook_secret');
        if (! is_string($url) || ! filter_var($url, FILTER_VALIDATE_URL) || parse_url($url, PHP_URL_SCHEME) !== 'https') {
            $this->error('Provide a public HTTPS URL, or configure APP_URL with HTTPS.');

            return self::FAILURE;
        }
        if (! preg_match('/^[A-Za-z0-9_-]{1,256}$/', $secret)) {
            $this->error('Configure TELEGRAM_WEBHOOK_SECRET (1–256 letters, digits, underscores or hyphens).');

            return self::FAILURE;
        }
        try {
            $bot->call('setWebhook', ['url' => $url, 'secret_token' => $secret, 'allowed_updates' => ['message', 'my_chat_member']]);
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
        $this->info('Telegram webhook set: '.$url);

        return self::SUCCESS;
    }
}
