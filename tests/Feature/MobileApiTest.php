<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ActivityPeriod;
use App\Models\BonusPayout;
use App\Models\LedgerAccount;
use App\Models\Notification;
use App\Models\Order;
use App\Models\PaymentSetting;
use App\Models\User;
use App\Models\UserPeriodActivity;
use App\Models\UserProgram;
use App\Services\ActivityPeriodService;
use App\Services\Auth\MobileTokenService;
use App\Services\WalletService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\CommerceFixtures;
use Tests\TestCase;

final class MobileApiTest extends TestCase
{
    use CommerceFixtures;
    use LazilyRefreshDatabase;

    public function test_protected_endpoints_return_401_without_a_valid_bearer_token(): void
    {
        $this->getJson('/api/v1/dashboard')->assertUnauthorized()->assertJsonMissingPath('component');
        $this->getJson('/api/v1/profile')->assertUnauthorized();
        $this->withToken(str_repeat('a', 96))->getJson('/api/v1/catalog')->assertUnauthorized();
    }

    public function test_api_responses_are_private_and_cookie_less(): void
    {
        $response = $this->getJson('/api/v1/catalog')->assertOk();

        $response->assertHeader('Cache-Control', 'max-age=0, no-store, private')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertSame([], $response->headers->getCookies());
        $this->assertNotNull($response->headers->get('X-Flow-Token'));
    }

    public function test_login_uses_existing_credentials_and_returns_only_public_account_fields(): void
    {
        $user = User::factory()->create();

        $response = $this->postJson('/api/v1/login', ['phone' => $user->phone, 'password' => 'password']);

        $response->assertOk()->assertJsonPath('token_type', 'Bearer')->assertJsonPath('user.publicId', $user->public_id)
            ->assertJsonMissingPath('user.password')->assertJsonMissingPath('user.remember_token')->assertJsonMissingPath('props');
        $this->assertDatabaseHas('mobile_tokens', ['user_id' => $user->id, 'access_hash' => hash('sha256', $response->json('access_token'))]);
        $this->withToken($response->json('access_token'))->getJson('/api/v1/auth/me')->assertJsonPath('user.id', $user->id);
    }

    public function test_invalid_credentials_return_422_without_issuing_tokens(): void
    {
        $user = User::factory()->create();

        $this->postJson('/api/v1/login', ['phone' => $user->phone, 'password' => 'incorrect-password'])
            ->assertUnprocessable()->assertJsonValidationErrors('auth');

        $this->assertDatabaseCount('mobile_tokens', 0);
    }

    public function test_expired_access_can_refresh_and_reused_refresh_revokes_the_family(): void
    {
        $user = User::factory()->create();
        $pair = app(MobileTokenService::class)->issue($user);
        $this->travel(16)->minutes();
        $this->withToken($pair['access_token'])->getJson('/api/v1/profile')->assertUnauthorized();

        $rotated = $this->postJson('/api/v1/auth/refresh', ['refresh_token' => $pair['refresh_token']])->assertOk()->json();
        $this->withToken($rotated['access_token'])->getJson('/api/v1/profile')->assertJsonPath('user.id', $user->id);
        $this->postJson('/api/v1/auth/refresh', ['refresh_token' => $pair['refresh_token']])->assertUnauthorized();
        $this->withToken($rotated['access_token'])->getJson('/api/v1/profile')->assertUnauthorized();
    }

    public function test_logout_revokes_access_and_refresh(): void
    {
        $pair = $this->authenticateMobile(User::factory()->create());

        $this->postJson('/api/v1/auth/logout', ['refresh_token' => $pair['refresh_token']])->assertOk();

        $this->getJson('/api/v1/profile')->assertUnauthorized();
        $this->postJson('/api/v1/auth/refresh', ['refresh_token' => $pair['refresh_token']])->assertUnauthorized();
    }

    public function test_banned_users_and_password_changes_invalidate_tokens(): void
    {
        $user = User::factory()->create();
        $this->authenticateMobile($user);
        $user->forceFill(['banned_at' => now()])->save();
        $this->getJson('/api/v1/profile')->assertUnauthorized();
        $user->forceFill(['banned_at' => null, 'password' => 'changed-password'])->save();
        $this->getJson('/api/v1/profile')->assertUnauthorized();
    }

    public function test_dashboard_shares_web_period_and_bonus_results_without_private_activity_fields(): void
    {
        $this->travelTo(now()->setDate(2026, 10, 16)->startOfDay());
        $user = User::factory()->create(['balance' => '123.45', 'gift_balance' => '18.90']);
        $period = app(ActivityPeriodService::class)->at();
        UserPeriodActivity::factory()->create(['user_id' => $user->id, 'activity_period_id' => $period->id,
            'cashback' => '0.10', 'invite' => '0.20', 'binary' => '35.05', 'personal_pv' => '12.34', 'left_pv' => '15.50', 'right_pv' => '20.10']);

        $this->authenticateMobile($user);
        // Without an active program none of it would be paid.
        $this->getJson('/api/v1/dashboard')->assertOk()->assertJsonPath('payouts.total', '0.00')->assertJsonPath('payouts.matchedPv', '15.50')
            // The Start program needs all 25 PV in one order whatever was bought before.
            ->assertJsonPath('payouts.remainingPv', '25.00');
        UserProgram::factory()->create(['user_id' => $user->id]);
        $this->getJson('/api/v1/dashboard')->assertOk()->assertJsonPath('payouts.total', '35.35')->assertJsonPath('payouts.bonuses.cashback', '0.10')
            ->assertJsonPath('payouts.matchedPv', '15.50')->assertJsonPath('payouts.remainingPv', '0.00')
            ->assertJsonPath('payouts.wallets.gift_balance', '18.90')->assertJsonPath('payouts.period.id', $period->id)
            ->assertJsonMissingPath('payouts.activity.user_id')->assertJsonMissingPath('component')->assertJsonMissingPath('props');
    }

    public function test_past_settled_period_uses_actual_payouts_for_the_same_user(): void
    {
        $this->travelTo(now()->setDate(2026, 10, 16)->startOfDay());
        $user = User::factory()->create();
        $past = ActivityPeriod::factory()->create(['starts_at' => '2026-09-07 19:00:00', 'ends_at' => '2026-10-07 19:00:00', 'status' => 'settled']);
        BonusPayout::factory()->create(['user_id' => $user->id, 'activity_period_id' => $past->id, 'type' => 'cashback', 'amount' => '7.50']);
        BonusPayout::factory()->create(['activity_period_id' => $past->id, 'type' => 'invite', 'amount' => '999.00']);
        $this->authenticateMobile($user);

        $this->getJson('/api/v1/dashboard?period='.$past->id)->assertJsonPath('payouts.total', '7.50')
            ->assertJsonPath('payouts.bonuses.source', 'payouts')->assertJsonPath('payouts.isCurrent', false);
    }

    public function test_balance_is_the_same_exact_wallet_summary_as_the_web(): void
    {
        $user = User::factory()->create(['balance' => '9999999999999.99', 'gift_balance' => '0.01']);
        LedgerAccount::create(['user_id' => $user->id, 'type' => 'user', 'asset_code' => 'BALANCE']);
        $summary = app(WalletService::class)->monthlySummary($user);
        $this->authenticateMobile($user);

        $this->getJson('/api/v1/balance')->assertJsonPath('wallet.balance', '9999999999999.99')->assertJsonPath('wallet.gift_balance', '0.01')->assertJsonPath('summary', $summary);
        $this->getJson('/api/v1/transactions')->assertJsonCount(0, 'data');
    }

    public function test_orders_are_paginated_and_other_users_orders_are_hidden(): void
    {
        $user = User::factory()->create();
        $own = Order::factory()->create(['user_id' => $user->id]);
        $other = Order::factory()->create();
        $this->authenticateMobile($user);

        $this->getJson('/api/v1/orders?per_page=1')->assertJsonCount(1, 'data')->assertJsonPath('data.0.public_id', $own->public_id)->assertJsonPath('meta.total', 1);
        $this->getJson('/api/v1/orders/'.$other->public_id)->assertNotFound();
        $this->getJson('/api/v1/orders/'.$own->public_id)->assertJsonMissingPath('data.user_id');
    }

    public function test_catalog_cart_and_checkout_use_the_existing_commerce_service(): void
    {
        $user = User::factory()->create(['balance' => '100.00']);
        $product = $this->product(price: '25.00');
        $data = $this->checkoutData();
        $this->authenticateMobile($user);

        $this->getJson('/api/v1/catalog/products')->assertOk()->assertJsonPath('products.data.0.id', $product->id)->assertJsonMissingPath('seo');
        $this->postJson('/api/v1/ru/cart', ['type' => 'product_purchase', 'product_id' => $product->id, 'quantity' => 1])->assertOk();
        $this->getJson('/api/v1/ru/cart')->assertJsonPath('quote.total', '25.00');
        $order = $this->postJson('/api/v1/ru/checkout', $data)->assertCreated()->assertJsonPath('order.total', '25.00')->json('order.public_id');
        $this->assertDatabaseHas('orders', ['public_id' => $order, 'user_id' => $user->id, 'total' => '25.00']);
        $this->assertDatabaseCount('cart_items', 0);
    }

    public function test_locale_defaults_to_russian_and_explicit_choice_persists_on_the_account(): void
    {
        $this->getJson('/api/v1/register')->assertHeader('Content-Language', 'ru')->assertJsonPath('offer.locale', 'ru')->assertJsonMissingPath('props');
        $user = User::factory()->create();
        $this->authenticateMobile($user);
        $this->postJson('/api/v1/locale', ['locale' => 'kk'])->assertJsonPath('locale', 'kk');
        $this->assertDatabaseHas('users', ['id' => $user->id, 'locale' => 'kk']);
        $this->getJson('/api/v1/profile')->assertHeader('Content-Language', 'kk')->assertJsonPath('user.locale', 'kk');
        $this->postJson('/api/v1/locale', ['locale' => 'en'])->assertUnprocessable();
    }

    public function test_maintenance_returns_503_instead_of_an_inertia_redirect(): void
    {
        $this->authenticateMobile(User::factory()->create());
        PaymentSetting::whereKey(1)->update(['office_maintenance_enabled' => true]);

        $this->getJson('/api/v1/dashboard')->assertServiceUnavailable()->assertJsonStructure(['message']);
    }

    public function test_branch_selection_is_bound_to_the_verified_flow_and_cannot_select_another_account(): void
    {
        $uzbek = User::factory()->create();
        $kazakh = User::factory()->create(['phone' => $uzbek->phone, 'market' => 'KZ']);
        $login = $this->postJson('/api/v1/login', ['phone' => $uzbek->phone, 'password' => 'password'])
            ->assertJsonPath('next', '/login/branch')->assertJsonMissingPath('access_token');
        $this->withHeader('X-Flow-Token', $login->headers->get('X-Flow-Token'));
        $this->getJson('/api/v1/login/branch')->assertJsonCount(2, 'accounts')->assertJsonMissingPath('props');
        $this->postJson('/api/v1/login/branch', ['market' => 'INVALID'])->assertUnprocessable();
        $this->postJson('/api/v1/login/branch', ['market' => 'KZ'])->assertJsonPath('user.id', $kazakh->id)->assertJsonStructure(['access_token', 'refresh_token']);
    }

    public function test_notification_reads_and_tree_visibility_are_scoped_to_the_token_owner(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $notification = Notification::create(['user_id' => $other->id, 'type' => 'test', 'title' => 'Private', 'message' => 'Private', 'created_at' => now()]);
        $this->authenticateMobile($user);

        $this->getJson('/api/v1/notifications')->assertJsonCount(0, 'data');
        $this->patchJson('/api/v1/notifications/'.$notification->id.'/read')->assertNotFound();
        $this->getJson('/api/v1/tree/subtree?public_id='.$other->public_id)->assertNotFound();
        $this->assertDatabaseHas('notifications', ['id' => $notification->id, 'read_at' => null]);
    }

    public function test_invalid_checkout_and_cart_ownership_do_not_mutate_another_users_cart(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $product = $this->product();
        $this->authenticateMobile($owner);
        $this->postJson('/api/v1/ru/cart', ['type' => 'product_purchase', 'product_id' => $product->id])->assertOk();
        $cartId = DB::table('cart_items')->where('user_id', $owner->id)->value('id');
        $this->authenticateMobile($other);

        $this->patchJson('/api/v1/ru/cart/'.$cartId, ['quantity' => 0])->assertNotFound();
        $this->postJson('/api/v1/ru/checkout', [])->assertUnprocessable()->assertJsonValidationErrors(['wallet', 'delivery_method']);
        $this->assertDatabaseHas('cart_items', ['id' => $cartId, 'user_id' => $owner->id]);
        $this->assertDatabaseCount('orders', 0);
    }

    /** @return array<string, mixed> */
    private function authenticateMobile(User $user): array
    {
        $tokens = app(MobileTokenService::class)->issue($user);
        $this->withToken($tokens['access_token']);

        return $tokens;
    }
}
