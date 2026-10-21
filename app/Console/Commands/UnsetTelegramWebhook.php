<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Telegram\TelegramBot;
use Illuminate\Console\Command;
use RuntimeException;

final class UnsetTelegramWebhook extends Command
{
    protected $signature = 'telegram:webhook:unset';

    protected $description = 'Remove the Telegram bot webhook without discarding pending updates';

    public function handle(TelegramBot $bot): int
    {
        try {
            $bot->call('deleteWebhook', ['drop_pending_updates' => false]);
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
        $this->info('Telegram webhook removed.');

        return self::SUCCESS;
    }
}
