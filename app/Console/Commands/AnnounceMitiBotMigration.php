<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\TelegramSubscriber;
use App\Services\Telegram\TelegramApiException;
use App\Services\Telegram\TelegramBot;
use Illuminate\Console\Command;

/**
 * One-time cutover message: the retired MITI bot tells its former
 * subscribers (imported with source=legacy_miti) to open the unified bot.
 * Telegram does not let one bot write to another bot's users, so this is
 * the only way to reach those who never started the unified bot.
 */
final class AnnounceMitiBotMigration extends Command
{
    protected $signature = 'miti:announce-bot-migration {--dry-run : Count the recipients without sending} {--limit=0 : Send to at most this many people}';

    protected $description = 'Send former MITI bot subscribers a link to the unified bot, through the retired MITI bot';

    public function handle(TelegramBot $bot): int
    {
        $token = (string) config('miti.legacy.bot_token');
        $recipients = TelegramSubscriber::query()->where('source', 'legacy_miti')->orderBy('id');
        $total = (clone $recipients)->count();
        $this->info(sprintf('%d former MITI bot subscribers.', $total));
        if ($this->option('dry-run')) {
            return self::SUCCESS;
        }
        if ($token === '') {
            $this->error('Set MITI_LEGACY_BOT_TOKEN to the retired MITI bot token.');

            return self::FAILURE;
        }
        if (! $this->confirm(sprintf('Send the migration message to %d people through the old MITI bot?', $total), true)) {
            return self::FAILURE;
        }

        $limit = max(0, (int) $this->option('limit'));
        $sent = 0;
        $failed = 0;
        $link = $bot->startLink();
        foreach ($recipients->cursor() as $subscriber) {
            if ($limit > 0 && $sent + $failed >= $limit) {
                break;
            }
            $locale = in_array($subscriber->language_code, ['ru', 'uz', 'kk'], true) ? $subscriber->language_code : 'ru';
            try {
                $bot->call('sendMessage', ['chat_id' => $subscriber->chat_id, 'text' => __('miti.botMigration', ['link' => $link], $locale)], token: $token);
                $sent++;
            } catch (TelegramApiException $exception) {
                if ($exception->isRateLimited()) {
                    sleep(max(1, (int) $exception->retryAfter));
                }
                $failed++;
            }
            usleep(40_000);
        }
        $this->info(sprintf('Sent: %d, failed: %d.', $sent, $failed));

        return self::SUCCESS;
    }
}
