<?php

declare(strict_types=1);

namespace Tests\Feature\Services\Auth;

use App\Enums\TelegramVerificationPurpose;
use App\Models\TelegramVerification;
use App\Models\User;
use App\Services\Auth\TelegramVerificationService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class TelegramVerificationServiceTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.telegram.bot_username' => 'test_bot', 'services.telegram.bot_token' => 'test-token']);
    }

    #[TestWith(['ru', '15 минут'])]
    #[TestWith(['kk', '15 минут'])]
    #[TestWith(['uz', '15 daqiqa'])]
    public function test_contact_confirmation_sends_hashed_otp_without_creating_an_account(string $locale, string $validityText): void
    {
        $this->freezeTime();
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/bottest-token/sendMessage' => Http::response(['ok' => true])]);
        $service = app(TelegramVerificationService::class);
        $issued = $service->issue(TelegramVerificationPurpose::Registration, '+998901234567', $locale);
        $service->bind($issued->token, 12345);

        $confirmed = $service->confirmContact(12345, '998901234567', 'test_user');

        $this->assertDatabaseCount('users', 0);
        $this->assertNull($confirmed->verified_at);
        $this->assertNotNull($confirmed->otp_hash);
        $this->assertSame(now()->addMinutes(15)->timestamp, $confirmed->otp_expires_at->timestamp);
        $this->assertSame(hash('sha256', $issued->token), $confirmed->token_hash);
        Http::assertSent(fn ($request): bool => $request['chat_id'] === 12345
            && $request['parse_mode'] === 'Markdown'
            && preg_match('/`\d{6}`/', $request['text']) === 1
            && str_contains($request['text'], $validityText));
    }

    public function test_code_is_single_use_and_resend_becomes_available_at_exactly_fifteen_minutes(): void
    {
        $this->freezeTime();
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/bottest-token/sendMessage' => Http::response(['ok' => true])]);
        $service = app(TelegramVerificationService::class);
        $issued = $service->issue(TelegramVerificationPurpose::Registration, '+998901234567', 'ru');
        $service->bind($issued->token, 123);
        $service->confirmContact(123, '+998901234567', null);
        preg_match('/(?<!\d)\d{6}(?!\d)/', Http::recorded()->last()[0]['text'], $matches);
        $oldHash = $issued->verification->fresh()->otp_hash;
        try {
            $service->resend($issued->verification);
            $this->fail('Early resend succeeded.');
        } catch (ValidationException $exception) {
            $this->assertSame(__('messages.otpWait'), $exception->errors()['code'][0]);
        }
        $this->travel(15)->minutes();
        try {
            $service->verify($issued->verification, $matches[0]);
            $this->fail('Expired code succeeded.');
        } catch (ValidationException $exception) {
            $this->assertSame(__('messages.otpExpired'), $exception->errors()['code'][0]);
        }
        $service->resend($issued->verification);
        $this->assertNotSame($oldHash, $issued->verification->fresh()->otp_hash);
        preg_match('/(?<!\d)\d{6}(?!\d)/', Http::recorded()->last()[0]['text'], $newMatches);
        $service->verify($issued->verification, $newMatches[0]);
        $this->assertNotNull($issued->verification->fresh()->verified_at);
        $this->assertNull($issued->verification->fresh()->otp_hash);
        Http::assertSentCount(2);
        $this->expectException(ValidationException::class);
        $service->verify($issued->verification, $newMatches[0]);
    }

    public function test_five_wrong_attempts_block_a_correct_code_until_resend(): void
    {
        $verification = TelegramVerification::factory()->create(['otp_hash' => Hash::make('123456'), 'otp_expires_at' => now()->addMinutes(15),
            'contact_verified_at' => now(), 'telegram_user_id' => 123]);
        $service = app(TelegramVerificationService::class);
        for ($attempt = 0; $attempt < 5; $attempt++) {
            try {
                $service->verify($verification, '000000');
                $this->fail('Wrong code accepted.');
            } catch (ValidationException) {
            }
        }
        $this->assertSame(5, $verification->fresh()->attempts);
        try {
            $service->verify($verification, '123456');
            $this->fail('Locked code accepted.');
        } catch (ValidationException $exception) {
            $this->assertSame(__('messages.otpAttempts'), $exception->errors()['code'][0]);
        }
        $this->assertNull($verification->fresh()->verified_at);
    }

    #[TestWith(['wrong_phone'])]
    #[TestWith(['expired'])]
    #[TestWith(['revoked'])]
    #[TestWith(['already_linked'])]
    public function test_invalid_contact_never_sends_a_code(string $condition): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/bottest-token/sendMessage' => Http::response(['ok' => true])]);
        $service = app(TelegramVerificationService::class);
        $issued = $service->issue(TelegramVerificationPurpose::Registration, '+998901234567', 'ru');
        $service->bind($issued->token, 123);
        if ($condition === 'expired') {
            $issued->verification->update(['expires_at' => now()]);
        } elseif ($condition === 'revoked') {
            $service->revoke($issued->verification);
        } elseif ($condition === 'already_linked') {
            User::factory()->create(['telegram_user_id' => 123]);
        }
        try {
            $service->confirmContact(123, $condition === 'wrong_phone' ? '+998901234568' : '+998901234567', null);
            $this->fail('Invalid contact accepted.');
        } catch (ValidationException) {
            $this->assertNull($issued->verification->fresh()->contact_verified_at);
        }
        Http::assertNothingSent();
    }

    public function test_bound_token_cannot_be_claimed_by_a_different_telegram_user(): void
    {
        $service = app(TelegramVerificationService::class);
        $issued = $service->issue(TelegramVerificationPurpose::Registration, '+998901234567', 'ru');
        $service->bind($issued->token, 123);
        try {
            $service->bind($issued->token, 456);
            $this->fail('Token rebound.');
        } catch (ValidationException) {
            $this->assertSame(123, $issued->verification->fresh()->telegram_user_id);
        }
    }

    #[TestWith(['start'])]
    #[TestWith(['contact'])]
    public function test_old_notification_linking_requests_are_rejected_without_linking_an_account(string $action): void
    {
        Http::fake();
        $user = User::factory()->create(['phone' => '+998901234567']);
        $token = str_repeat('a', 43);
        $verification = TelegramVerification::factory()->create([
            'user_id' => $user->id,
            'token_hash' => hash('sha256', $token),
            'telegram_user_id' => 123,
            'bound_at' => now(),
        ]);
        DB::table('telegram_verifications')->where('id', $verification->id)->update(['purpose' => 'telegram_link']);
        $service = app(TelegramVerificationService::class);

        try {
            if ($action === 'start') {
                $service->bind($token, 123);
            } else {
                $service->confirmContact(123, $user->phone, null);
            }
            $this->fail('An old notification linking request was accepted.');
        } catch (ValidationException $exception) {
            $this->assertSame(__('messages.verificationExpired'), $exception->errors()['code'][0]);
        }

        $this->assertNull($user->fresh()->telegram_user_id);
        $this->assertDatabaseHas('telegram_verifications', [
            'id' => $verification->id,
            'contact_verified_at' => null,
            'otp_hash' => null,
            'consumed_at' => null,
        ]);
        Http::assertNothingSent();
    }

    public function test_delivery_failure_rolls_back_contact_and_otp_for_webhook_retry(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/bottest-token/sendMessage' => Http::response(['ok' => false], 403)]);
        $service = app(TelegramVerificationService::class);
        $issued = $service->issue(TelegramVerificationPurpose::Registration, '+998901234567', 'ru');
        $service->bind($issued->token, 123);
        try {
            $service->confirmContact(123, '+998901234567', null);
            $this->fail('Failed delivery accepted.');
        } catch (\RuntimeException) {
            $this->assertNull($issued->verification->fresh()->contact_verified_at);
            $this->assertNull($issued->verification->fresh()->otp_hash);
        }
        Http::assertSentCount(1);
    }

    public function test_contact_replay_does_not_send_a_second_code(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/bottest-token/sendMessage' => Http::response(['ok' => true])]);
        $service = app(TelegramVerificationService::class);
        $issued = $service->issue(TelegramVerificationPurpose::Registration, '+998901234567', 'ru');
        $service->bind($issued->token, 123);
        $service->confirmContact(123, '+998901234567', null);
        $service->confirmContact(123, '+998901234567', null);
        Http::assertSentCount(1);
    }
}
