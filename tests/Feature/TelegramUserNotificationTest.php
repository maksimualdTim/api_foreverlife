<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Notification;
use App\Models\TelegramSubscriber;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class TelegramUserNotificationTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.telegram.bot_token' => 'test-token', 'services.telegram.mini_app_url' => 'https://app.example.com/tg']);
        Http::preventStrayRequests();
    }

    public function test_notification_is_sent_to_the_linked_telegram_account_after_commit(): void
    {
        Http::fake(['https://api.telegram.org/bottest-token/sendMessage' => Http::response(['ok' => true, 'result' => []])]);
        $user = User::factory()->create(['telegram_user_id' => 555]);

        DB::transaction(function () use ($user): void {
            $this->notify($user, 'Получен перевод', 'Иван <Admin> отправил(а) вам 10 у.е.');
            Http::assertNothingSent();
        });

        Http::assertSentCount(1);
        Http::assertSent(fn ($request): bool => $request['chat_id'] === 555 && $request['parse_mode'] === 'HTML'
            && $request['text'] === "🔔 <b>Получен перевод</b>\n\nИван &lt;Admin&gt; отправил(а) вам 10 у.е."
            && $request['reply_markup']['inline_keyboard'][0][0]['web_app']['url'] === 'https://app.example.com/tg');
    }

    public function test_users_without_telegram_and_rolled_back_notifications_send_nothing(): void
    {
        $this->notify(User::factory()->create(), 'Начислен бонус', 'Кэшбэк: 5 у.е.');
        try {
            DB::transaction(function (): void {
                $this->notify(User::factory()->create(['telegram_user_id' => 777]), 'Начислен бонус', 'Бинар: 5 у.е.');
                throw new \RuntimeException('rollback');
            });
        } catch (\RuntimeException) {
        }

        Http::assertNothingSent();
    }

    public function test_blocked_bot_marks_the_subscriber_inactive_without_failing(): void
    {
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => false, 'error_code' => 403, 'description' => 'Forbidden: bot was blocked by the user'], 403)]);
        $user = User::factory()->create(['telegram_user_id' => 888]);
        TelegramSubscriber::query()->create(['telegram_user_id' => 888, 'chat_id' => 888, 'user_id' => $user->id, 'source' => 'bot', 'is_active' => true, 'started_at' => now()]);

        $this->notify($user, 'Начислен бонус', 'Hamkor бонус: 3 у.е.');

        $this->assertFalse(TelegramSubscriber::query()->sole()->is_active);
    }

    private function notify(User $user, string $title, string $message): void
    {
        Notification::query()->create(['user_id' => $user->id, 'type' => 'test', 'title' => $title, 'message' => $message, 'data' => [], 'created_at' => now()]);
    }
}
