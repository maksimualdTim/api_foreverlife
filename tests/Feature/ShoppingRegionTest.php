<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\CartItem;
use App\Models\PackageVariant;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\Support\InteractsWithApi;
use Tests\TestCase;

/** The visitor context the website chrome reads from GET /api/v1/session. */
final class ShoppingRegionTest extends TestCase
{
    use InteractsWithApi;
    use LazilyRefreshDatabase;

    public function test_guest_defaults_to_uzbekistan_and_sees_the_internal_rate(): void
    {
        $this->api('GET', '/session')->assertOk()
            ->assertJsonPath('user', null)
            ->assertJsonPath('region.code', 'UZ')
            ->assertJsonPath('region.currency', 'UZS')
            ->assertJsonPath('region.locked', false)
            ->assertJsonHas('region.rate')
            ->assertJsonPath('cartCount', 0)
            ->assertJsonPath('impersonation.active', false);
    }

    public function test_guest_can_choose_kazakhstan_and_unknown_regions_fall_back(): void
    {
        $this->api('GET', '/session', headers: ['X-Region' => 'KZ'])->assertOk()
            ->assertJsonPath('region.code', 'KZ')
            ->assertJsonPath('region.currency', 'KZT');
        $this->api('GET', '/session', headers: ['X-Region' => 'RU'])->assertJsonPath('region.code', 'UZ');
    }

    public function test_signed_in_user_region_follows_the_phone_number(): void
    {
        $this->signIn(User::factory()->create(['market' => 'UZ', 'phone' => '+77011234567']));

        $this->api('GET', '/session', headers: ['X-Region' => 'UZ'])
            ->assertOk()
            ->assertJsonPath('region.code', 'KZ')
            ->assertJsonPath('region.currency', 'KZT')
            ->assertJsonPath('region.locked', true);
    }

    public function test_cart_count_sums_only_the_current_users_quantities(): void
    {
        $user = User::factory()->create();
        $otherUser = User::factory()->create();
        CartItem::factory()->create(['user_id' => $user->id, 'quantity' => 3]);
        $variant = PackageVariant::factory()->create();
        CartItem::factory()->create(['user_id' => $user->id, 'product_id' => null, 'package_variant_id' => $variant->id, 'line_key' => 'package:'.$variant->id, 'type' => 'package_purchase']);
        CartItem::factory()->create(['user_id' => $otherUser->id, 'quantity' => 8]);
        $this->signIn($user);

        $this->api('GET', '/session')->assertJsonPath('cartCount', 4)->assertJsonPath('user.id', $user->id);
    }

    public function test_the_signed_in_account_is_never_publicly_cached(): void
    {
        $this->signIn(User::factory()->create(['first_name' => 'PrivateFirstname']));

        $response = $this->api('GET', '/session')->assertOk()->assertHeaderMissing('ETag')
            ->assertJsonPath('user.firstName', 'PrivateFirstname')->assertJsonMissingPath('user.password');

        $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function test_the_legacy_session_endpoint_is_gone(): void
    {
        $this->getJson('/website/session')->assertNotFound();
    }
}
