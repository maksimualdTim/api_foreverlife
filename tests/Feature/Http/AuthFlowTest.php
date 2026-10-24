<?php

declare(strict_types=1);

namespace Tests\Feature\Http;

use App\Models\Product;
use App\Models\TelegramVerification;
use App\Models\User;
use App\Services\Auth\TelegramVerificationService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\InteractsWithApi;
use Tests\TestCase;

class AuthFlowTest extends TestCase
{
    use InteractsWithApi;
    use LazilyRefreshDatabase;

    public function test_login_normalizes_kazakh_phone_and_authenticates_the_kz_branch(): void
    {
        $user = User::factory()->create(['market' => 'KZ', 'phone' => '+77012345678']);

        $response = $this->api('POST', '/login', ['phone' => '+7 (701) 234-56-78', 'password' => 'password', 'remember' => true])
            ->assertOk()->assertJsonPath('status', 'authenticated')->assertJsonPath('remember', true)
            ->assertJsonPath('user.publicId', $user->public_id)->assertJsonPath('intent', null);

        $this->assertTokensIssuedFor($response, $user);
    }

    public function test_two_matching_branches_require_explicit_branch_choice_and_consume_selection_session(): void
    {
        User::factory()->create(['phone' => '+998901234567']);
        $kz = User::factory()->create(['phone' => '+998901234567', 'market' => 'KZ']);

        $this->api('POST', '/login', ['phone' => '+998901234567', 'password' => 'password'])
            ->assertOk()->assertJsonPath('status', 'branch_selection_required')->assertJsonPath('next', '/login/branch')
            ->assertJsonMissingPath('access_token');
        $this->assertDatabaseCount('mobile_tokens', 0);

        $selected = $this->api('POST', '/login/branch', ['market' => 'KZ'])->assertOk()->assertJsonPath('user.id', $kz->id);
        $this->assertTokensIssuedFor($selected, $kz);

        $this->api('POST', '/login/branch', ['market' => 'UZ'])->assertUnprocessable()->assertJsonPath('errors.auth.0', 'login_expired');
    }

    public function test_branch_choice_expires_after_five_minutes(): void
    {
        User::factory()->create(['phone' => '+998901234567']);
        User::factory()->create(['phone' => '+998901234567', 'market' => 'KZ']);
        $this->api('POST', '/login', ['phone' => '+998901234567', 'password' => 'password'])->assertJsonPath('status', 'branch_selection_required');

        $this->travel(6)->minutes();

        $this->api('GET', '/login/branch')->assertUnprocessable()->assertJsonPath('errors.auth.0', 'login_expired');
        $this->api('POST', '/login/branch', ['market' => 'KZ'])->assertUnprocessable();
        $this->assertDatabaseCount('mobile_tokens', 0);
    }

    public function test_signed_in_clients_cannot_start_sign_in_flows(): void
    {
        $this->signIn(User::factory()->create());

        $this->api('POST', '/login', ['phone' => '+998901234567', 'password' => 'password'])
            ->assertStatus(409)->assertJsonPath('code', 'already_authenticated');
        $this->api('GET', '/register')->assertStatus(409);
    }

    #[TestWith(['phone', '+998000000000'])]
    #[TestWith(['phone', ['invalid']])]
    #[TestWith(['first_name', ['invalid']])]
    #[TestWith(['last_name', ['invalid']])]
    #[TestWith(['first_name', 'xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx'])]
    #[TestWith(['agreement_accepted', false])]
    #[TestWith(['password_confirmation', 'different'])]
    public function test_registration_validation_prevents_any_account_or_verification_creation(string $field, mixed $value): void
    {
        config(['services.telegram.bot_username' => 'test_bot']);
        $sponsor = User::factory()->create();
        $data = ['first_name' => 'Test', 'last_name' => 'Partner', 'phone' => '+77012345678', 'sponsor_id' => $sponsor->id,
            'password' => 'password', 'password_confirmation' => 'password', 'agreement_accepted' => true];
        $data[$field] = $value;
        $this->api('POST', '/register', $data)->assertUnprocessable()
            ->assertJsonValidationErrors($field === 'password_confirmation' ? 'password' : $field);
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('telegram_verifications', 0);
    }

    public function test_registration_survives_refresh_and_only_website_otp_creates_and_authenticates_account(): void
    {
        config(['services.telegram.bot_username' => 'test_bot', 'services.telegram.bot_token' => 'test-token']);
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/bottest-token/sendMessage' => Http::response(['ok' => true])]);
        $sponsor = User::factory()->create();
        $this->api('POST', '/register', $this->registrationData($sponsor))->assertOk()
            ->assertJsonPath('verification.contactConfirmed', false)->assertJsonPath('draft.first_name', 'Test');
        $pending = $this->flowState('registration.pending');
        $service = app(TelegramVerificationService::class);
        $service->bind($pending['token'], 123);
        $service->confirmContact(123, '+998901234567', 'partner');
        preg_match('/(?<!\d)\d{6}(?!\d)/', Http::recorded()->last()[0]['text'], $code);

        $this->api('GET', '/register')->assertOk()->assertJsonPath('verification.contactConfirmed', true)
            ->assertJsonStructure(['verification' => ['otpExpiresAt']])->assertJsonMissingPath('draft.password');
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('mobile_tokens', 0);

        $verified = $this->api('POST', '/register/verify', ['code' => $code[0]])->assertCreated()->assertJsonPath('status', 'authenticated');
        $user = User::where('phone', '+998901234567')->firstOrFail();
        $this->assertTokensIssuedFor($verified, $user);
        $this->assertSame(123, $user->telegram_user_id);
        $this->assertNull($this->flowState('registration.pending'));
        $this->assertDatabaseHas('ledger_accounts', ['user_id' => $user->id]);
        Http::assertSentCount(1);
    }

    public function test_editing_registration_revokes_old_link_and_code_and_restores_nonsecret_fields(): void
    {
        config(['services.telegram.bot_username' => 'test_bot']);
        $sponsor = User::factory()->create();
        $this->api('POST', '/register', $this->registrationData($sponsor))->assertOk();
        $oldId = $this->flowState('registration.pending.id');

        $this->api('POST', '/register/edit')->assertOk()->assertJsonPath('verification', null)
            ->assertJsonPath('draft.first_name', 'Test')->assertJsonPath('sponsor.id', $sponsor->id)->assertJsonMissingPath('draft.password');
        $this->assertNotNull(TelegramVerification::findOrFail($oldId)->revoked_at);
        $data = $this->registrationData($sponsor);
        $data['phone'] = '+998901234568';
        $this->api('POST', '/register', $data)->assertOk();
        $this->assertDatabaseCount('users', 1);
        $this->assertNotSame($oldId, $this->flowState('registration.pending.id'));
    }

    public function test_telegram_can_only_be_linked_with_verified_mini_app_init_data(): void
    {
        $user = User::factory()->create();
        $this->signIn($user);

        $this->api('GET', '/telegram/link')->assertStatus(405);
        $this->api('DELETE', '/telegram/link')->assertStatus(405);
        $this->api('POST', '/telegram/link')->assertUnprocessable()->assertJsonValidationErrors('init_data');
        $this->api('POST', '/telegram/link', ['init_data' => 'user=%7B%22id%22%3A1%7D&auth_date=1&hash=00'])->assertUnprocessable();
        $this->assertNull($user->refresh()->telegram_user_id);
        $this->assertDatabaseCount('telegram_verifications', 0);
    }

    public function test_missing_bot_configuration_keeps_registration_form_and_creates_no_account(): void
    {
        config(['services.telegram.bot_username' => '']);
        $sponsor = User::factory()->create();
        $this->api('POST', '/register', $this->registrationData($sponsor))->assertUnprocessable()->assertJsonValidationErrors('phone');
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('telegram_verifications', 0);
        $this->assertNull($this->flowState('registration.pending'));
    }

    public function test_otp_from_another_flow_cannot_register_an_account(): void
    {
        config(['services.telegram.bot_username' => 'test_bot']);
        $sponsor = User::factory()->create();
        $this->api('POST', '/register', $this->registrationData($sponsor))->assertOk();
        $this->startNewFlow();
        $this->api('POST', '/register/verify', ['code' => '123456'])->assertNotFound();
        $this->assertDatabaseCount('users', 1);
        $this->assertDatabaseCount('mobile_tokens', 0);
    }

    public function test_a_forged_flow_token_starts_an_empty_flow(): void
    {
        config(['services.telegram.bot_username' => 'test_bot']);
        $sponsor = User::factory()->create();
        $this->api('POST', '/register', $this->registrationData($sponsor))->assertOk();

        $this->json('GET', '/api/v1/register', [], ['X-Flow-Token' => 'forged'])->assertOk()->assertJsonPath('verification', null);
    }

    /** @return array<string, mixed> */
    private function registrationData(User $sponsor): array
    {
        return ['first_name' => 'Test', 'last_name' => 'Partner', 'phone' => '+998901234567', 'sponsor_id' => $sponsor->id,
            'password' => 'password', 'password_confirmation' => 'password', 'agreement_accepted' => true];
    }

    public function test_guests_cannot_access_wallet_notifications_tree_or_settings(): void
    {
        foreach (['/dashboard', '/balance', '/tree', '/profile', '/notifications', '/transactions'] as $route) {
            $this->api('GET', $route)->assertUnauthorized();
        }
        $this->api('PATCH', '/profile/password', ['current_password' => 'password', 'new_password' => 'password2'])->assertUnauthorized();
    }

    public function test_sponsor_search_exposes_only_active_partner_results(): void
    {
        $active = User::factory()->create(['first_name' => 'Visible']);
        User::factory()->unverified()->create(['first_name' => 'Visible']);
        User::factory()->create(['first_name' => 'Visible', 'role' => 'manager']);
        $this->api('GET', '/register/sponsors?search=Visible')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $active->id);
    }

    public function test_verified_registration_restores_guest_shopping_intent_and_notifies_real_sponsor_once(): void
    {
        config(['services.telegram.bot_username' => 'test_bot', 'services.telegram.bot_token' => 'test-token']);
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/bottest-token/sendMessage' => Http::response(['ok' => true])]);
        $sponsor = User::factory()->create();
        $product = Product::factory()->create();
        $this->api('POST', '/ru/shopping/intent', ['action' => 'favorites', 'type' => 'product_purchase', 'product_id' => $product->id])
            ->assertOk()->assertJsonPath('status', 'remembered');
        $this->api('POST', '/register', $this->registrationData($sponsor))->assertOk();
        $pending = $this->flowState('registration.pending');
        $service = app(TelegramVerificationService::class);
        $service->bind($pending['token'], 123);
        $service->confirmContact(123, '+998901234567', 'partner');
        preg_match('/(?<!\d)\d{6}(?!\d)/', Http::recorded()->last()[0]['text'], $code);

        $this->api('POST', '/register/verify', ['code' => $code[0]])->assertCreated()
            ->assertJsonPath('intent.status', 'completed')->assertJsonPath('intent.url', '/ru/favorites');
        $user = User::where('phone', '+998901234567')->sole();
        $this->assertDatabaseHas('favorites', ['user_id' => $user->id, 'product_id' => $product->id]);
        $this->assertDatabaseHas('notifications', ['user_id' => $sponsor->id, 'type' => 'new_sponsored_partner']);
        $this->assertDatabaseCount('notifications', 1);
        $this->assertDatabaseHas('ledger_accounts', ['user_id' => $user->id, 'asset_code' => 'GIFT_BALANCE']);
        Http::assertSentCount(1);
    }

    public function test_login_replays_a_guest_cart_intent_once(): void
    {
        $user = User::factory()->create();
        $product = Product::factory()->create();
        $this->api('POST', '/ru/shopping/intent', ['action' => 'cart', 'type' => 'product_purchase', 'product_id' => $product->id])
            ->assertOk()->assertJsonPath('status', 'remembered');

        $this->api('POST', '/login', ['phone' => $user->phone, 'password' => 'password'])->assertOk()
            ->assertJsonPath('intent.action', 'cart')->assertJsonPath('intent.url', '/ru/cart');

        $this->assertDatabaseHas('cart_items', ['user_id' => $user->id, 'product_id' => $product->id, 'quantity' => 1]);
        $this->assertNull($this->flowState('shopping.intent'));
    }
}
