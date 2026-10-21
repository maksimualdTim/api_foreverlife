<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\CartItem;
use App\Models\Order;
use App\Models\Package;
use App\Models\PackageVariant;
use App\Models\ProductRegion;
use App\Models\Region;
use App\Models\User;
use App\Services\CartService;
use App\Services\OrderService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\CommerceFixtures;
use Tests\TestCase;

final class StorefrontImprovementsTest extends TestCase
{
    use CommerceFixtures;
    use LazilyRefreshDatabase;

    public function test_phone_region_controls_prices_delivery_currency_and_stock_even_when_account_market_differs(): void
    {
        $user = User::factory()->create(['market' => 'UZ', 'phone' => '+7 (701) 234-56-78', 'balance' => '100']);
        $product = $this->product(price: '10.00');
        ProductRegion::factory()->create(['product_id' => $product->id, 'region' => 'kk', 'price' => '25.00', 'pv' => 40, 'stock' => 5]);
        $this->actingAs($user)->postJson('/api/v1/ru/cart', ['type' => 'product_purchase', 'product_id' => $product->id, 'quantity' => 2]);
        $data = $this->checkoutData(Region::factory()->create(['country' => 'KZ']));
        $this->getJson('/api/v1/ru/cart')->assertOk()
            ->assertJsonPath('region.code', 'KZ')
            ->assertJsonPath('region.locked', true)
            ->assertJsonPath('quote.lines.0.unitsTotal', '50.00')
            ->assertJsonPath('quote.lines.0.unitPrice', '25000.00')
            ->assertJsonPath('quote.currency', 'KZT');
        $this->postJson('/api/v1/ru/checkout', [...$data, 'region_id' => Region::factory()->create(['country' => 'UZ'])->id])->assertJsonValidationErrors('region_id');
        $this->postJson('/api/v1/ru/checkout', [...$data, 'region' => 'uz', 'price' => '0.01'])->assertSuccessful();
        $order = Order::sole();
        $this->assertSame('50.00', $order->total);
        $this->assertSame('KZ', $order->market);
        $this->assertSame('KZT', $order->currency);
        $this->assertSame('50000.00', $order->original_total);
        $this->assertSame('50.00', $user->fresh()->balance);
        $this->assertDatabaseHas('product_regions', ['product_id' => $product->id, 'region' => 'kk', 'stock' => 3]);
        $this->assertDatabaseHas('product_regions', ['product_id' => $product->id, 'region' => 'uz', 'stock' => 10]);
    }

    public function test_current_rates_only_change_public_currency_prices_and_never_convert_the_wallet_debit_again(): void
    {
        $user = User::factory()->create(['balance' => '100']);
        $product = $this->product(price: '12.34');
        $data = $this->checkoutData();
        $this->getJson('/api/v1/catalog/products/'.$product->slug)->assertOk()
            ->assertJsonPath('product.price', '123400.00')
            ->assertJsonPath('region.currency', 'UZS');
        app(CartService::class)->add($user, ['type' => 'product_purchase', 'product_id' => $product->id, 'quantity' => 3]);
        $first = app(OrderService::class)->checkout($user, $data);
        $this->assertSame('37.02', $first->total);
        $this->assertSame('370200.00', $first->original_total);
        $this->assertSame('62.98', $user->fresh()->balance);
        DB::table('payment_settings')->where('id', 1)->update(['usd_uzs_rate' => '15000']);
        $this->getJson('/api/v1/catalog/products/'.$product->slug)->assertOk()
            ->assertJsonPath('product.price', '185100.00');
        app(CartService::class)->add($user, ['type' => 'product_purchase', 'product_id' => $product->id]);
        $second = app(OrderService::class)->checkout($user, [...$data, 'idempotency_key' => (string) Str::uuid()]);
        $this->assertSame('12.34', $second->total);
        $this->assertSame('185100.00', $second->original_total);
        $this->assertSame('50.64', $user->fresh()->balance);
        $this->assertSame('10000.0000', $first->fresh()->exchange_rate);
        $this->assertSame('0.00', DB::table('ledger_entries')->sum('amount'));
    }

    public function test_favorites_toggle_for_products_and_packages_and_are_isolated_between_users(): void
    {
        $user = User::factory()->create();
        $product = $this->product();
        $package = Package::query()->where('code', 'pro')->sole();
        $package->update(['is_active' => true]);
        foreach ([['type' => 'product_purchase', 'product_id' => $product->id], ['type' => 'package_purchase', 'package_id' => $package->id]] as $data) {
            $this->actingAs($user)->postJson('/api/v1/ru/favorites', $data)->assertJsonPath('favorite', true);
            $this->getJson('/api/v1/ru/favorites')->assertOk()
                ->assertJsonCount(1, 'cards')
                ->assertJsonPath('cards.0.kind', $data['type'] === 'product_purchase' ? 'product' : 'program')
                ->assertJsonPath('cards.0.id', $data[$data['type'] === 'product_purchase' ? 'product_id' : 'package_id']);
            $this->postJson('/api/v1/ru/favorites', $data)->assertJsonPath('favorite', false);
            $this->assertDatabaseCount('favorites', 0);
            $this->postJson('/api/v1/ru/favorites', [...$data, 'favorite' => true])->assertJsonPath('favorite', true);
            $this->postJson('/api/v1/ru/favorites', [...$data, 'favorite' => false])->assertJsonPath('favorite', false);
        }
        $this->postJson('/api/v1/ru/favorites', ['type' => 'product_purchase', 'product_id' => $product->id])->assertJsonPath('favorite', true);
        $this->getJson('/api/v1/catalog/products/'.$product->slug)->assertOk()
            ->assertJsonPath('product.favorited', true);
        $this->withHeader('X-Inertia', 'true')->postJson('/api/v1/ru/favorites', ['type' => 'product_purchase', 'product_id' => $product->id, 'favorite' => false])->assertSuccessful();
        $this->flushHeaders();
        $this->assertDatabaseCount('favorites', 0);
        $this->postJson('/api/v1/ru/favorites', ['type' => 'product_purchase', 'product_id' => $product->id])->assertJsonPath('favorite', true);
        $this->actingAs(User::factory()->create())->getJson('/api/v1/catalog/products?category=cosmetics')->assertOk()
            ->assertJsonPath('products.data.0.favorited', false);
    }

    public function test_guests_choose_the_price_region_and_only_product_lines_change_quantity(): void
    {
        $product = $this->product();
        $variant = PackageVariant::factory()->create();
        $variant->products()->attach($product, ['quantity' => 1]);
        $this->getJson('/api/v1/catalog/products/'.$product->slug)->assertOk()
            ->assertJsonPath('region.locked', false);
        $this->withHeader('X-Region', 'KZ')->getJson('/api/v1/catalog/products/'.$product->slug)->assertOk()
            ->assertJsonPath('region.code', 'KZ')->assertJsonPath('region.locked', false);
        $this->withHeader('X-Region', 'RU')->getJson('/api/v1/catalog/products/'.$product->slug)->assertJsonPath('region.code', 'UZ');
        $user = User::factory()->create();
        app(CartService::class)->add($user, ['type' => 'package_purchase', 'package_variant_id' => $variant->id]);
        app(CartService::class)->add($user, ['type' => 'product_purchase', 'product_id' => $product->id]);
        $package = CartItem::query()->where('type', 'package_purchase')->sole();
        $line = CartItem::query()->where('type', 'product_purchase')->sole();

        $this->actingAs($user)->patchJson('/api/v1/ru/cart/'.$package->id, ['quantity' => 2])->assertJsonValidationErrors('quantity');
        $this->patchJson('/api/v1/ru/cart/'.$line->id, ['quantity' => 4])->assertOk()->assertJsonPath('updated', true)->assertJsonPath('cartCount', 5);

        $this->assertSame([1, 4], [$package->fresh()->quantity, $line->fresh()->quantity]);
    }

    public function test_catalog_conversion_preserves_original_values_rates_and_historical_orders(): void
    {
        $migration = require database_path('migrations/2026_10_16_062303_convert_catalog_prices_to_conventional_units.php');
        $migration->down();
        DB::table('payment_settings')->where('id', 1)->update(['usd_uzs_rate' => '10000', 'usd_kzt_rate' => '500']);
        $product = $this->product(price: '125000');
        $package = Package::factory()->create(['prices' => ['UZ' => '1100000', 'KZ' => '110000']]);
        $order = Order::factory()->create(['total' => '17.89', 'original_total' => '200000']);
        $migration->up();
        $this->assertDatabaseHas('product_regions', ['product_id' => $product->id, 'price' => '12.50']);
        $this->assertSame(['KZ' => '220.00', 'UZ' => '110.00'], $package->fresh()->prices);
        $this->assertSame('17.89', $order->fresh()->total);
        $this->assertSame('200000.00', $order->fresh()->original_total);
        $original = json_decode(DB::table('product_regions')->where('product_id', $product->id)->value('legacy_currency_price'), true);
        $this->assertSame('125000.00', $original['price']);
        $this->assertSame('10000.0000', $original['rate']);
        $migration->down();
        $this->assertDatabaseHas('product_regions', ['product_id' => $product->id, 'price' => '125000']);
        $this->assertSame(['KZ' => '110000', 'UZ' => '1100000'], $package->fresh()->prices);
        $migration->up();
    }
}
