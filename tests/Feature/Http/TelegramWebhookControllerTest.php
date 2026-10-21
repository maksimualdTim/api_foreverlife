<?php

declare(strict_types=1);

namespace Tests\Feature\Http;

use App\Enums\TelegramVerificationPurpose;
use App\Services\Auth\TelegramVerificationService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class TelegramWebhookControllerTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.telegram.webhook_secret' => 'secret', 'services.telegram.bot_username' => 'test_bot', 'services.telegram.bot_token' => 'test-token']);
    }

    public function test_returns_403_for_missing_or_incorrect_webhook_secret(): void
    {
        Http::preventStrayRequests();
        $this->postJson('/api/telegram/webhook', [])->assertForbidden();
        $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'wrong')->postJson('/api/telegram/webhook', [])->assertForbidden();
        Http::assertNothingSent();
    }

    #[TestWith(['ru', 'Поделиться моим контактом'])]
    #[TestWith(['kk', 'Өз контактімен бөлісу'])]
    #[TestWith(['uz', 'O‘z kontaktimni ulashish'])]
    public function test_start_requests_own_contact_in_registration_language(string $locale, string $button): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/bottest-token/sendMessage' => Http::response(['ok' => true])]);
        $issued = app(TelegramVerificationService::class)->issue(TelegramVerificationPurpose::Registration, '+998901234567', $locale);
        $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'secret')->postJson('/api/telegram/webhook', [
            'message' => ['from' => ['id' => 123], 'chat' => ['id' => 123, 'type' => 'private'], 'text' => '/start '.$issued->token],
        ])->assertOk()->assertJson(['ok' => true]);
        $this->assertSame(123, $issued->verification->fresh()->telegram_user_id);
        Http::assertSent(fn ($request): bool => $request['reply_markup']['keyboard'][0][0]['request_contact'] === true
            && $request['reply_markup']['keyboard'][0][0]['text'] === $button);
    }

    public function test_forwarded_contact_is_rejected_and_own_contact_sends_otp_without_activation(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/bottest-token/sendMessage' => Http::response(['ok' => true])]);
        $service = app(TelegramVerificationService::class);
        $issued = $service->issue(TelegramVerificationPurpose::Registration, '+998901234567', 'ru');
        $service->bind($issued->token, 123);
        $message = ['from' => ['id' => 123], 'chat' => ['id' => 123, 'type' => 'private'], 'contact' => ['user_id' => 456, 'phone_number' => '998901234567']];
        $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'secret')->postJson('/api/telegram/webhook', ['message' => $message])->assertOk();
        $this->assertNull($issued->verification->fresh()->otp_hash);
        $message['contact']['user_id'] = 123;
        $this->postJson('/api/telegram/webhook', ['message' => $message])->assertOk();
        $this->assertNotNull($issued->verification->fresh()->otp_hash);
        $this->assertNull($issued->verification->fresh()->verified_at);
        $this->assertDatabaseCount('users', 0);
        Http::assertSentCount(2);
    }

    public function test_group_updates_cannot_bind_registration_or_send_messages(): void
    {
        Http::preventStrayRequests();
        $issued = app(TelegramVerificationService::class)->issue(TelegramVerificationPurpose::Registration, '+998901234567', 'ru');
        $this->withHeader('X-Telegram-Bot-Api-Secret-Token', 'secret')->postJson('/api/telegram/webhook', [
            'message' => ['from' => ['id' => 123], 'chat' => ['id' => -100, 'type' => 'group'], 'text' => '/start '.$issued->token],
        ])->assertOk();
        $this->assertNull($issued->verification->fresh()->telegram_user_id);
        Http::assertNothingSent();
    }
}
