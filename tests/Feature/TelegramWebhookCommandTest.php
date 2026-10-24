<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TelegramWebhookCommandTest extends TestCase
{
    public function test_commands_set_protected_webhook_and_unset_without_dropping_updates(): void
    {
        config(['services.telegram.bot_token' => 'test-token', 'services.telegram.webhook_secret' => 'test_secret']);
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/bottest-token/setWebhook' => Http::response(['ok' => true]),
            'https://api.telegram.org/bottest-token/deleteWebhook' => Http::response(['ok' => true])]);
        $this->artisan('telegram:webhook:set', ['url' => 'https://example.com/api/telegram/webhook'])->assertSuccessful();
        $this->artisan('telegram:webhook:unset')->assertSuccessful();
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/setWebhook') && $request['secret_token'] === 'test_secret'
            && $request['url'] === 'https://example.com/api/telegram/webhook' && $request['allowed_updates'] === ['message', 'my_chat_member']);
        $this->assertFalse(Http::recorded()->last()[0]['drop_pending_updates']);
    }

    public function test_insecure_url_or_missing_secret_fails_without_calling_telegram(): void
    {
        Http::preventStrayRequests();
        config(['services.telegram.webhook_secret' => '']);
        $this->artisan('telegram:webhook:set', ['url' => 'https://example.com/api/telegram/webhook'])->assertFailed();
        config(['services.telegram.webhook_secret' => 'secret']);
        $this->artisan('telegram:webhook:set', ['url' => 'http://example.com/api/telegram/webhook'])->assertFailed();
        Http::assertNothingSent();
    }

    public function test_telegram_api_rejection_returns_command_failure(): void
    {
        config(['services.telegram.bot_token' => 'test-token']);
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/bottest-token/deleteWebhook' => Http::response(['ok' => false], 401)]);
        $this->artisan('telegram:webhook:unset')->assertFailed();
        Http::assertSentCount(1);
    }
}
