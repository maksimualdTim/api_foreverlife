<?php

declare(strict_types=1);

namespace Tests\Feature\Http;

use App\Enums\TelegramVerificationPurpose;
use App\Models\TelegramVerification;
use App\Models\User;
use App\Services\Auth\MobileTokenService;
use App\Services\Auth\TelegramVerificationService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\InteractsWithApi;
use Tests\TestCase;

class PasswordResetControllerTest extends TestCase
{
    use InteractsWithApi;
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.telegram.bot_username' => 'test_bot', 'services.telegram.bot_token' => 'test-token']);
    }

    public function test_linked_account_gets_code_directly_and_can_reset_password_only_after_otp(): void
    {
        $this->freezeTime();
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/bottest-token/sendMessage' => Http::response(['ok' => true])]);
        $user = User::factory()->create(['phone' => '+998901234567', 'telegram_user_id' => 123]);
        $existing = app(MobileTokenService::class)->issue($user);
        $oldRemember = $user->remember_token;
        $this->api('POST', '/forgot-password', ['phone' => $user->phone])->assertOk()->assertJsonPath('verification.contactConfirmed', true);
        $pending = $this->flowState('password.recovery');
        preg_match('/(?<!\d)\d{6}(?!\d)/', Http::recorded()->last()[0]['text'], $code);

        $this->api('POST', '/reset-password', ['password' => 'new-password', 'password_confirmation' => 'new-password'])
            ->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->assertTrue(Hash::check('password', $user->fresh()->password));
        $this->api('POST', '/forgot-password/verify', ['code' => $code[0]])->assertOk()->assertJsonPath('verification.verified', true);
        $this->api('GET', '/forgot-password')->assertJsonPath('verification.verified', true);
        $this->api('POST', '/reset-password', ['password' => 'new-password', 'password_confirmation' => 'different'])
            ->assertUnprocessable()->assertJsonValidationErrors('password');
        $this->api('POST', '/reset-password', ['password' => 'new-password', 'password_confirmation' => 'new-password'])
            ->assertOk()->assertExactJson(['status' => 'password_reset']);
        $this->assertTrue(Hash::check('new-password', $user->fresh()->password));
        $this->assertNotSame($oldRemember, $user->fresh()->remember_token);
        $this->assertNotNull(TelegramVerification::findOrFail($pending['id'])->consumed_at);
        $this->assertNull($this->flowState('password.recovery'));
        $this->assertDatabaseCount('mobile_tokens', 1);
        Http::assertSent(fn ($request): bool => $request['chat_id'] === 123);
        $this->api('POST', '/reset-password', ['password' => 'another-password', 'password_confirmation' => 'another-password'])->assertNotFound();

        // Every client signed in with the old password is signed out.
        $this->withToken($existing['access_token'])->getJson('/api/v1/profile')->assertUnauthorized();
        $this->postJson('/api/v1/auth/refresh', ['refresh_token' => $existing['refresh_token']])->assertUnauthorized();
    }

    public function test_unlinked_account_requires_own_contact_before_code_and_links_telegram_after_password_reset(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/bottest-token/sendMessage' => Http::response(['ok' => true])]);
        $user = User::factory()->create(['phone' => '+998901234567']);
        $this->api('POST', '/forgot-password', ['phone' => $user->phone])->assertOk();
        $this->api('GET', '/forgot-password')->assertJsonPath('verification.contactConfirmed', false);
        Http::assertNothingSent();
        $service = app(TelegramVerificationService::class);
        $service->bind($this->flowState('password.recovery.token'), 123);
        $service->confirmContact(123, $user->phone, 'partner');
        $this->assertNull($user->fresh()->telegram_user_id);
        preg_match('/(?<!\d)\d{6}(?!\d)/', Http::recorded()->last()[0]['text'], $code);
        $this->api('POST', '/forgot-password/verify', ['code' => $code[0]])->assertOk();
        $this->api('POST', '/reset-password', ['password' => 'new-password', 'password_confirmation' => 'new-password'])->assertOk();
        $this->assertSame(123, $user->fresh()->telegram_user_id);
        $this->assertSame('partner', $user->fresh()->telegram_username);
        $this->assertTrue(Hash::check('new-password', $user->fresh()->password));
    }

    public function test_reset_updates_only_the_chosen_legacy_branch_after_phone_lookup(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/bottest-token/sendMessage' => Http::response(['ok' => true])]);
        $uz = User::factory()->create(['phone' => '+998901234567', 'telegram_user_id' => 123]);
        $kz = User::factory()->create(['phone' => $uz->phone, 'market' => 'KZ', 'telegram_user_id' => 456]);

        $this->api('POST', '/forgot-password', ['phone' => $uz->phone, 'market' => 'KZ'])->assertOk()
            ->assertJsonPath('verification', null)->assertJsonPath('branchSelection.phone', $uz->phone)
            ->assertJsonPath('branchSelection.markets', ['UZ', 'KZ']);
        $this->assertDatabaseCount('telegram_verifications', 0);
        Http::assertNothingSent();
        $this->api('POST', '/forgot-password/branch', ['market' => 'KZ'])->assertOk()->assertJsonPath('branchSelection', null);
        $verification = TelegramVerification::findOrFail($this->flowState('password.recovery.id'));
        $this->assertSame($kz->id, $verification->user_id);
        $this->assertNull($this->flowState('password.recovery_branch'));
        preg_match('/(?<!\d)\d{6}(?!\d)/', Http::recorded()->last()[0]['text'], $code);
        $this->api('POST', '/forgot-password/verify', ['code' => $code[0]])->assertOk();
        $this->api('POST', '/reset-password', ['password' => 'new-password', 'password_confirmation' => 'new-password'])->assertOk();
        $this->assertTrue(Hash::check('password', $uz->fresh()->password));
        $this->assertTrue(Hash::check('new-password', $kz->fresh()->password));
        Http::assertSent(fn ($request): bool => $request['chat_id'] === 456);
    }

    #[TestWith(['UZ'])]
    #[TestWith(['KZ'])]
    public function test_single_market_phone_continues_without_branch_selection(string $market): void
    {
        Http::preventStrayRequests();
        $user = User::factory()->create(['market' => $market]);

        $this->api('POST', '/forgot-password', ['phone' => $user->phone])->assertOk();

        $this->api('GET', '/forgot-password')->assertJsonPath('branchSelection', null)->assertJsonPath('verification.contactConfirmed', false);
        $this->assertSame($user->id, TelegramVerification::findOrFail($this->flowState('password.recovery.id'))->user_id);
        Http::assertNothingSent();
    }

    public function test_branch_selection_requires_a_current_phone_lookup_and_rejects_expired_selection(): void
    {
        $this->freezeTime();
        Http::preventStrayRequests();
        $this->api('POST', '/forgot-password/branch', ['market' => 'KZ'])->assertUnprocessable()->assertJsonValidationErrors('phone');
        $uz = User::factory()->create();
        User::factory()->create(['phone' => $uz->phone, 'market' => 'KZ']);
        $this->api('POST', '/forgot-password', ['phone' => $uz->phone])->assertOk();
        $this->travel(5)->minutes();

        $this->api('POST', '/forgot-password/branch', ['market' => 'KZ'])->assertUnprocessable()->assertJsonValidationErrors('phone');

        $this->assertNull($this->flowState('password.recovery_branch'));
        $this->assertDatabaseCount('telegram_verifications', 0);
        Http::assertNothingSent();
    }

    public function test_canceling_branch_selection_returns_to_phone_entry(): void
    {
        $uz = User::factory()->create();
        User::factory()->create(['phone' => $uz->phone, 'market' => 'KZ']);
        $this->api('POST', '/forgot-password', ['phone' => $uz->phone])->assertOk();

        $this->api('DELETE', '/forgot-password')->assertOk()->assertJsonPath('verification', null)->assertJsonPath('branchSelection', null);

        $this->api('GET', '/forgot-password')->assertJsonPath('verification', null)->assertJsonPath('branchSelection', null);
        $this->assertNull($this->flowState('password.recovery_branch'));
    }

    public function test_blocked_legacy_branch_cannot_receive_recovery_code(): void
    {
        Http::preventStrayRequests();
        $uz = User::factory()->create();
        User::factory()->create(['phone' => $uz->phone, 'market' => 'KZ', 'status' => 'blocked']);
        $this->api('POST', '/forgot-password', ['phone' => $uz->phone])->assertOk();

        $this->api('POST', '/forgot-password/branch', ['market' => 'KZ'])->assertUnprocessable()->assertJsonValidationErrors('phone');

        $this->assertDatabaseCount('telegram_verifications', 0);
        Http::assertNothingSent();
    }

    #[TestWith(['expired'])]
    #[TestWith(['blocked'])]
    #[TestWith(['banned'])]
    #[TestWith(['deleted'])]
    #[TestWith(['revoked'])]
    public function test_unavailable_grant_or_account_never_changes_password(string $condition): void
    {
        $this->freezeTime();
        $user = User::factory()->create();
        $verification = TelegramVerification::factory()->for($user)->create(['purpose' => TelegramVerificationPurpose::PasswordReset,
            'phone' => $user->phone, 'telegram_user_id' => 123, 'contact_verified_at' => now(), 'verified_at' => now(), 'token_hash' => hash('sha256', 'token')]);
        if ($condition === 'expired') {
            $this->travel(15)->minutes();
        } elseif ($condition === 'blocked') {
            $user->update(['status' => 'blocked']);
        } elseif ($condition === 'banned') {
            $user->forceFill(['banned_at' => now()])->save();
        } elseif ($condition === 'deleted') {
            $user->delete();
        } elseif ($condition === 'revoked') {
            $verification->update(['revoked_at' => now()]);
        }
        $this->seedFlow(['password.recovery' => ['id' => $verification->id, 'token' => 'token']]);
        $response = $this->api('POST', '/reset-password', ['password' => 'new-password', 'password_confirmation' => 'new-password']);
        if ($condition === 'revoked') {
            $response->assertNotFound();
        } else {
            $response->assertUnprocessable()->assertJsonValidationErrors('code');
        }
        $this->assertSame($user->password, User::withTrashed()->findOrFail($user->id)->password);
    }

    public function test_refresh_preserves_expired_code_and_resend_is_rejected_before_expiry(): void
    {
        $this->freezeTime();
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/bottest-token/sendMessage' => Http::response(['ok' => true])]);
        $user = User::factory()->create(['telegram_user_id' => 123]);
        $this->api('POST', '/forgot-password', ['phone' => $user->phone])->assertOk();
        $pendingId = $this->flowState('password.recovery.id');
        $originalExpiry = TelegramVerification::findOrFail($pendingId)->otp_expires_at->toISOString();
        $this->api('POST', '/forgot-password/resend')->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->api('GET', '/forgot-password')->assertJsonPath('verification.otpExpiresAt', $originalExpiry);
        $this->travel(15)->minutes();
        $this->api('GET', '/forgot-password')->assertJsonPath('verification.id', $pendingId);
        $this->api('POST', '/forgot-password/resend')->assertOk();
        $this->assertSame(now()->addMinutes(15)->timestamp, TelegramVerification::findOrFail($pendingId)->otp_expires_at->timestamp);
        Http::assertSentCount(2);
    }

    public function test_new_recovery_request_cannot_bypass_existing_code_cooldown(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/bottest-token/sendMessage' => Http::response(['ok' => true])]);
        $user = User::factory()->create(['telegram_user_id' => 123]);
        $this->api('POST', '/forgot-password', ['phone' => $user->phone])->assertOk();
        $id = $this->flowState('password.recovery.id');
        $this->api('POST', '/forgot-password', ['phone' => $user->phone])->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->assertSame($id, $this->flowState('password.recovery.id'));
        Http::assertSentCount(1);
    }

    public function test_wrong_codes_lock_the_verification_after_the_attempt_limit(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/bottest-token/sendMessage' => Http::response(['ok' => true])]);
        $user = User::factory()->create(['telegram_user_id' => 123]);
        $this->api('POST', '/forgot-password', ['phone' => $user->phone])->assertOk();
        preg_match('/(?<!\d)\d{6}(?!\d)/', Http::recorded()->last()[0]['text'], $code);
        $wrong = $code[0] === '000000' ? '111111' : '000000';

        foreach (range(1, (int) config('registration.otp_max_attempts')) as $attempt) {
            $this->api('POST', '/forgot-password/verify', ['code' => $wrong])->assertUnprocessable();
        }

        $this->api('GET', '/forgot-password')->assertJsonPath('verification.locked', true);
        $this->api('POST', '/forgot-password/verify', ['code' => $code[0]])->assertUnprocessable()->assertJsonValidationErrors('code');
        $this->assertTrue(Hash::check('password', $user->fresh()->password));
    }
}
