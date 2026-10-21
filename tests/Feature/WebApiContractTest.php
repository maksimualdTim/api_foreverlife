<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Favorite;
use App\Models\LedgerAccount;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\Auth\MobileTokenService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\CommerceFixtures;
use Tests\Support\InteractsWithApi;
use Tests\TestCase;

/**
 * Operations the Next.js frontend relies on: explicit JSON results instead of
 * redirects and flash messages, and token behaviour of its server-side proxy.
 */
final class WebApiContractTest extends TestCase
{
    use CommerceFixtures;
    use InteractsWithApi;
    use LazilyRefreshDatabase;

    public function test_identical_concurrent_refreshes_receive_the_same_pair_and_others_revoke_the_family(): void
    {
        $user = User::factory()->create();
        $pair = app(MobileTokenService::class)->issue($user);
        $requestId = hash('sha256', $pair['refresh_token']);

        $first = $this->postJson('/api/v1/auth/refresh', ['refresh_token' => $pair['refresh_token']], ['X-Refresh-Request' => $requestId])->assertOk()->json();
        $second = $this->postJson('/api/v1/auth/refresh', ['refresh_token' => $pair['refresh_token']], ['X-Refresh-Request' => $requestId])->assertOk()->json();

        $this->assertSame($first['access_token'], $second['access_token']);
        $this->withToken($first['access_token'])->getJson('/api/v1/session')->assertJsonPath('user.id', $user->id);

        $this->travel(11)->seconds();
        $this->postJson('/api/v1/auth/refresh', ['refresh_token' => $pair['refresh_token']], ['X-Refresh-Request' => $requestId])->assertUnauthorized();
        $this->withToken($first['access_token'])->getJson('/api/v1/session')->assertUnauthorized();
    }

    public function test_password_change_issues_a_new_pair_to_the_caller_and_signs_out_other_clients(): void
    {
        $user = User::factory()->create();
        $other = app(MobileTokenService::class)->issue($user);
        $current = $this->signIn($user);

        $changed = $this->api('PATCH', '/profile/password', ['current_password' => 'password', 'new_password' => 'new-password-1', 'password_confirmation' => 'new-password-1'])
            ->assertOk()->assertJsonPath('ok', true)->assertJsonPath('user.id', $user->id);

        $this->assertTokensIssuedFor($changed, $user);
        $this->assertTrue(Hash::check('new-password-1', $user->fresh()->password));
        foreach ([$other['access_token'], $current['access_token']] as $token) {
            $this->withToken($token)->getJson('/api/v1/profile')->assertUnauthorized();
        }
        $this->withToken($changed->json('access_token'))->getJson('/api/v1/profile')->assertOk();
    }

    public function test_wrong_current_password_keeps_the_session(): void
    {
        $user = User::factory()->create();
        $this->signIn($user);

        $this->api('PATCH', '/profile/password', ['current_password' => 'wrong', 'new_password' => 'new-password-1', 'password_confirmation' => 'new-password-1'])
            ->assertUnprocessable()->assertJsonPath('code', 'INVALID_CURRENT_PASSWORD');
        $this->api('GET', '/profile')->assertOk();
    }

    public function test_transfer_answers_with_an_operation_result_and_is_idempotent(): void
    {
        Queue::fake();
        $sender = User::factory()->create(['balance' => '50.00']);
        $recipient = User::factory()->create();
        foreach ([$sender, $recipient] as $account) {
            LedgerAccount::create(['user_id' => $account->id, 'type' => 'user', 'asset_code' => 'BALANCE']);
        }
        $this->signIn($sender);
        $data = ['recipient_id' => $recipient->id, 'amount' => '10.00', 'request_id' => (string) Str::uuid()];

        $id = $this->api('POST', '/balance/transfers', $data)->assertOk()->assertJsonPath('status', 'transferred')->json('transaction_id');
        $this->api('POST', '/balance/transfers', $data)->assertOk()->assertJsonPath('transaction_id', $id);

        $this->assertSame('40.00', $sender->fresh()->balance);
        $this->assertSame('10.00', $recipient->fresh()->balance);
        $this->assertDatabaseCount('ledger_transactions', 1);
    }

    public function test_admin_user_operations_answer_with_their_result(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $user = User::factory()->create(['first_name' => 'Old']);
        $this->signIn($admin);

        $this->api('PATCH', '/admin/users/'.$user->public_id, ['first_name' => 'New', 'last_name' => $user->last_name, 'phone' => $user->phone, 'role' => 'partner'])
            ->assertOk()->assertJsonPath('status', 'updated');
        $this->assertSame('New', $user->fresh()->first_name);

        $this->api('POST', '/admin/users/'.$user->public_id.'/ban')->assertOk()->assertJsonPath('status', 'banned');
        $this->assertNotNull($user->fresh()->banned_at);
        $this->api('POST', '/admin/users/'.$admin->public_id.'/ban')->assertUnprocessable();
        $this->api('DELETE', '/admin/users/'.$user->public_id.'/ban')->assertOk()->assertJsonPath('status', 'unbanned');
        $this->assertNull($user->fresh()->banned_at);

        $this->api('GET', '/admin/users?search='.$user->public_id)->assertOk()
            ->assertJsonPath('users.data.0.id', $user->public_id)
            ->assertJsonPath('users.path', '/office/admin/users');
    }

    public function test_favorites_paginate_with_frontend_links(): void
    {
        $user = User::factory()->create();
        foreach (range(1, 25) as $index) {
            Favorite::factory()->create(['user_id' => $user->id, 'product_id' => $this->product()->id]);
        }
        $this->signIn($user);

        $this->api('GET', '/uz/favorites')->assertOk()
            ->assertJsonCount(24, 'cards')
            ->assertJsonPath('pagination.previous', null)
            ->assertJsonPath('pagination.next', '/uz/favorites?page=2')
            ->assertHeader('X-Robots-Tag', 'noindex');
        $this->api('GET', '/uz/favorites?page=2')->assertJsonCount(1, 'cards')->assertJsonPath('pagination.previous', '/uz/favorites');
    }

    public function test_favorite_toggle_answers_with_the_new_state(): void
    {
        $user = User::factory()->create();
        $product = Product::factory()->create();
        $this->signIn($user);

        $this->api('POST', '/ru/favorites', ['type' => 'product_purchase', 'product_id' => $product->id])->assertOk()->assertJsonPath('favorite', true);
        $this->api('POST', '/ru/favorites', ['type' => 'product_purchase', 'product_id' => $product->id, 'favorite' => false])->assertOk()->assertJsonPath('favorite', false);
        $this->assertDatabaseCount('favorites', 0);
    }

    public function test_order_confirmation_belongs_to_its_buyer(): void
    {
        $order = Order::factory()->create();
        $this->signIn(User::factory()->create());

        $this->api('GET', '/ru/orders/'.$order->public_id.'/confirmation')->assertNotFound();

        $this->signIn($order->user);
        $this->api('GET', '/ru/orders/'.$order->public_id.'/confirmation')->assertOk()
            ->assertJsonPath('order.publicId', $order->public_id)
            ->assertJsonPath('order.url', '/office/orders/'.$order->public_id);
    }

    public function test_cart_and_checkout_are_partner_only(): void
    {
        $this->signIn(User::factory()->create(['role' => 'manager']));

        $this->api('GET', '/ru/cart')->assertForbidden();
        $this->api('GET', '/ru/checkout')->assertForbidden();
    }
}
