<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Telegram\TelegramBot;
use Illuminate\Console\Command;
use RuntimeException;

/** Points the bot's menu button at the cabinet Mini App and publishes the bot commands. */
final class ConfigureTelegramMiniApp extends Command
{
    protected $signature = 'telegram:configure-mini-app {url? : HTTPS entry of the Mini App; defaults to TELEGRAM_MINI_APP_URL}';

    protected $description = 'Set the Telegram menu button to open the personal cabinet as a Mini App';

    public function handle(TelegramBot $bot): int
    {
        $url = $this->argument('url') ?? config('services.telegram.mini_app_url');
        if (! is_string($url) || ! filter_var($url, FILTER_VALIDATE_URL) || parse_url($url, PHP_URL_SCHEME) !== 'https') {
            $this->error('Provide the HTTPS Mini App URL (for example https://foreverlife.pro/tg) or set TELEGRAM_MINI_APP_URL.');

            return self::FAILURE;
        }

        try {
            foreach (['ru', 'uz', 'kk'] as $locale) {
                $bot->call('setMyCommands', ['language_code' => $locale, 'commands' => [
                    ['command' => 'start', 'description' => __('miti.botOpenCabinet', [], $locale)],
                    ['command' => 'cabinet', 'description' => __('miti.botOpenCabinet', [], $locale)],
                ]]);
            }
            $bot->call('setMyCommands', ['commands' => [
                ['command' => 'start', 'description' => __('miti.botOpenCabinet', [], 'ru')],
                ['command' => 'cabinet', 'description' => __('miti.botOpenCabinet', [], 'ru')],
            ]]);
            $bot->call('setChatMenuButton', ['menu_button' => ['type' => 'web_app', 'text' => 'Forever Life', 'web_app' => ['url' => $url]]]);
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
        $this->info('Mini App menu button set: '.$url);

        return self::SUCCESS;
    }
}
