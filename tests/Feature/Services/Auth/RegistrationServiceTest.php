<?php

declare(strict_types=1);

namespace Tests\Feature\Services\Auth;

use App\Enums\UserStatus;
use App\Models\TelegramVerification;
use App\Models\User;
use App\Services\Auth\RegistrationService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class RegistrationServiceTest extends TestCase
{
    use LazilyRefreshDatabase;

    #[TestWith(['UZ', 'ru'])]
    #[TestWith(['KZ', 'kk'])]
    #[TestWith(['UZ', 'uz'])]
    public function test_creates_active_account_in_sponsor_market_only_after_otp_with_offer_and_wallet(string $market, string $locale): void
    {
        config(['services.telegram.bot_username' => 'forever_test_bot']);
        $sponsor = User::factory()->create(['market' => $market]);
        $result = app(RegistrationService::class)->register($this->data($sponsor), $locale, '127.0.0.1', 'Test browser', $this->verification());

        $this->assertSame($market, $result->market);
        $this->assertSame(UserStatus::Active, $result->status);
        $this->assertTrue(Hash::check('test-password', $result->password));
        $this->assertDatabaseHas('user_agreements', ['user_id' => $result->id, 'locale' => $locale,
            'document_path' => '/documents/foreverlife_public_offer_'.$locale.'.pdf', 'ip_address' => '127.0.0.1']);
        $this->assertDatabaseHas('ledger_accounts', ['user_id' => $result->id, 'asset_code' => 'BALANCE']);
        $this->assertDatabaseHas('ledger_accounts', ['user_id' => $result->id, 'asset_code' => 'GIFT_BALANCE']);
        $this->assertDatabaseHas('notifications', ['user_id' => $sponsor->id, 'type' => 'new_sponsored_partner']);
        $this->assertDatabaseCount('notifications', 1);
        $this->assertSame(123, $result->telegram_user_id);
        $this->assertNotNull(TelegramVerification::query()->first()->consumed_at);
    }

    public function test_rejects_phone_already_registered_in_another_market(): void
    {
        config(['services.telegram.bot_username' => 'forever_test_bot']);
        $sponsor = User::factory()->create(['market' => 'KZ']);
        User::factory()->create(['phone' => '+998901234567', 'market' => 'UZ']);
        try {
            app(RegistrationService::class)->register($this->data($sponsor), 'kk', null, null, $this->verification());
            $this->fail('Duplicate phone was accepted.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('phone', $e->errors());
        }
        $this->assertDatabaseCount('users', 2);
        $this->assertDatabaseCount('user_agreements', 0);
    }

    #[TestWith(['blocked', 'partner'])]
    #[TestWith(['pending', 'partner'])]
    #[TestWith(['active', 'admin'])]
    public function test_rejects_unavailable_sponsor_without_partial_registration(string $status, string $role): void
    {
        $sponsor = User::factory()->create(compact('status', 'role'));
        try {
            app(RegistrationService::class)->register($this->data($sponsor), 'ru', null, null, $this->verification());
            $this->fail('Unavailable sponsor was accepted.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('sponsor_id', $e->errors());
        }
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('ledger_accounts', 0);
    }

    public function test_unverified_code_never_creates_an_account_wallet_or_agreement(): void
    {
        $sponsor = User::factory()->create();
        $verification = $this->verification();
        $verification->update(['verified_at' => null]);
        try {
            app(RegistrationService::class)->register($this->data($sponsor), 'ru', null, null, $verification);
            $this->fail('Unverified registration was accepted.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('users', 1);
            $this->assertDatabaseCount('ledger_accounts', 0);
            $this->assertDatabaseCount('user_agreements', 0);
        }
    }

    private function verification(): TelegramVerification
    {
        return TelegramVerification::factory()->create(['phone' => '+998901234567', 'telegram_user_id' => 123,
            'contact_verified_at' => now(), 'verified_at' => now()]);
    }

    private function data(User $sponsor): array
    {
        return ['first_name' => 'Aidar', 'last_name' => 'Test', 'phone' => '+998901234567',
            'password' => 'test-password', 'sponsor_id' => $sponsor->id, 'agreement_accepted' => true];
    }
}
