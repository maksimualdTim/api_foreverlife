<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\CartItem;
use App\Models\Order;
use App\Models\Package;
use App\Models\PackageEntitlement;
use App\Models\PackageUpgradeRule;
use App\Models\PackageVariant;
use App\Models\Product;
use App\Models\ProductRegion;
use App\Models\Region;
use App\Models\User;
use App\Models\UserProgram;
use App\Services\ProgramService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\InteractsWithApi;
use Tests\TestCase;

final class StorefrontCommerceTest extends TestCase
{
    use InteractsWithApi;
    use LazilyRefreshDatabase;

    private function product(int|string $pv = 40, string $price = '45.00', int $stock = 10): Product
    {
        return Product::factory()->has(ProductRegion::factory()->state(['region' => 'uz', 'pv' => $pv, 'price' => $price, 'stock' => $stock]), 'regions')->create();
    }

    /** The shop program of the given code, activated with the factory's prices and points. */
    private function program(string $code, array $attributes = []): Package
    {
        $package = Package::query()->where('code', $code)->sole();
        $package->update(['is_active' => true, 'prices' => ['UZ' => '110.00', 'KZ' => '110.00'], ...$attributes]);

        return $package;
    }

    private function checkoutData(): array
    {
        DB::table('payment_settings')->where('id', 1)->update(['usd_uzs_rate' => '10000', 'usd_kzt_rate' => '1000']);

        return ['idempotency_key' => (string) Str::uuid(), 'wallet' => 'regular_balance', 'delivery_method' => 'office_pickup', 'region_id' => Region::factory()->create()->id];
    }

    public function test_public_cart_shows_real_images_prices_pv_and_uses_storefront_layout(): void
    {
        $user = User::factory()->create();
        $product = $this->product();
        $this->actingAs($user)->postJson('/api/v1/ru/cart', ['type' => 'product_purchase', 'product_id' => $product->id, 'quantity' => 2])->assertOk()->assertJsonPath('url', '/ru/cart')->assertJsonPath('cartCount', 2);
        $this->checkoutData();

        $this->getJson('/api/v1/ru/cart')->assertOk()
            ->assertJsonPath('quote.lines.0.image', config('app.url').$product->gallery[0]['src'])
            ->assertJsonPath('quote.lines.0.unitsTotal', '90.00')
            ->assertJsonPath('quote.lines.0.linePoints', '80.00');
        $this->getJson('/api/v1/ru/favorites')->assertOk();
        $this->getJson('/api/v1/ru/checkout')->assertOk()
            ->assertJsonHas('wallets.regular_balance');
        $this->getJson('/api/v1/office/cart')->assertNotFound();
        $this->getJson('/api/v1/catalog/products/'.$product->slug)->assertOk();
    }

    public function test_guest_shopping_intent_is_applied_after_login_and_returns_to_public_cart(): void
    {
        $product = $this->product();
        $user = User::factory()->create(['password' => 'password']);
        $this->api('POST', '/ru/shopping/intent', ['action' => 'cart', 'type' => 'product_purchase', 'product_id' => $product->id])
            ->assertOk()->assertJsonPath('status', 'remembered');
        $this->assertDatabaseCount('cart_items', 0);

        $login = $this->api('POST', '/login', ['phone' => $user->phone, 'password' => 'password'])
            ->assertOk()->assertJsonPath('intent.status', 'completed')->assertJsonPath('intent.url', '/ru/cart');

        $this->assertDatabaseHas('cart_items', ['user_id' => $user->id, 'product_id' => $product->id, 'quantity' => 1]);
        $this->useTokensFrom($login);
        $this->api('GET', '/ru/cart')->assertJsonPath('quote.lines.0.name', $product->translations['ru']['name']);
    }

    public function test_guest_intent_validation_rejects_unknown_items(): void
    {
        $this->api('POST', '/ru/shopping/intent', ['action' => 'cart', 'type' => 'product_purchase', 'product_id' => 999999])
            ->assertUnprocessable()->assertJsonValidationErrors('product_id');
        $this->assertNull($this->flowState('shopping.intent'));
    }

    public function test_checkout_keeps_fractional_product_points(): void
    {
        Http::preventStrayRequests();
        $user = User::factory()->create(['balance' => '1000']);
        $product = $this->product(pv: '12.35');
        $this->actingAs($user)->postJson('/api/v1/ru/cart', ['type' => 'product_purchase', 'product_id' => $product->id, 'quantity' => 3]);

        $this->postJson('/api/v1/ru/checkout', [...$this->checkoutData(), 'wallet' => 'regular_balance'])->assertSuccessful();

        $order = Order::with('items')->sole();
        $this->assertSame('37.05', $order->pv);
        $this->assertSame('12.35', $order->items->sole()->pv);
        $this->assertSame('37.05', DB::table('pv_events')->sole()->amount);
    }

    #[TestWith(['regular_balance', '910.00', '1000.00', '80.00', 1])]
    #[TestWith(['gift_balance', '1000.00', '910.00', '0.00', 0])]
    public function test_checkout_is_atomic_idempotent_and_only_regular_funding_generates_pv(string $wallet, string $balance, string $gift, string $pv, int $events): void
    {
        Http::preventStrayRequests();
        $user = User::factory()->create(['balance' => '1000', 'gift_balance' => '1000']);
        $product = $this->product();
        $this->actingAs($user)->postJson('/api/v1/ru/cart', ['type' => 'product_purchase', 'product_id' => $product->id, 'quantity' => 2]);
        $data = [...$this->checkoutData(), 'wallet' => $wallet];

        $this->postJson('/api/v1/ru/checkout', $data)->assertSuccessful();
        $order = Order::sole();
        $this->postJson('/api/v1/ru/checkout', $data)->assertCreated()->assertJsonPath('order.public_id', $order->public_id)
            ->assertJsonPath('confirmationUrl', '/ru/orders/'.$order->public_id.'/confirmation');

        $this->assertSame('90.00', $order->total);
        $this->assertSame($pv, $order->pv);
        $this->assertSame($balance, $user->fresh()->balance);
        $this->assertSame($gift, $user->fresh()->gift_balance);
        $this->assertDatabaseHas('product_regions', ['product_id' => $product->id, 'stock' => 8]);
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('ledger_transactions', 1);
        $this->assertDatabaseCount('ledger_entries', 2);
        $this->assertDatabaseCount('pv_events', $events);
        $this->assertDatabaseCount('outbox_events', 2);
        $this->assertSame('0.00', DB::table('ledger_entries')->sum('amount'));
        $this->getJson('/api/v1/ru/orders/'.$order->public_id.'/confirmation')->assertOk()
            ->assertJsonPath('order.publicId', $order->public_id)
            ->assertJsonPath('order.total', '90.00');
        $this->actingAs(User::factory()->create())->getJson('/api/v1/orders/'.$order->public_id)->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_packages_and_products_share_one_cart_and_checkout_with_immutable_snapshots(): void
    {
        $user = User::factory()->create(['balance' => '1000']);
        $product = $this->product();
        $variant = PackageVariant::factory()->for($this->program('pro', ['pv' => '250', 'activity_periods' => 8]))->create();
        $variant->products()->attach($product, ['quantity' => 2]);
        $this->getJson('/api/v1/catalog')->assertOk()
            ->assertJsonPath('programs.0.code', 'pro');
        $this->getJson('/api/v1/catalog/programs/pro/variants/'.$variant->id)->assertOk()
            ->assertJsonPath('variant.name', $variant->name)
            ->assertJsonPath('variant.contents.0.name', $product->translations['ru']['name']);
        $this->actingAs($user)->postJson('/api/v1/ru/cart', ['type' => 'package_purchase', 'package_variant_id' => $variant->id])->assertSuccessful();
        $this->postJson('/api/v1/ru/cart', ['type' => 'product_purchase', 'product_id' => $product->id])->assertSuccessful();

        $this->postJson('/api/v1/ru/checkout', $this->checkoutData())->assertSuccessful();

        $order = Order::with('items')->sole();
        $this->assertSame('mixed_purchase', $order->type);
        $this->assertSame('155.00', $order->total);
        $this->assertSame('290.00', $order->pv);
        $this->assertDatabaseCount('package_entitlements', 1);
        $this->assertDatabaseHas('product_regions', ['product_id' => $product->id, 'stock' => 7]);
        $snapshot = $order->items->firstWhere('type', 'package_purchase')->snapshot;
        $variant->update(['name' => 'Changed']);
        $this->assertSame('Classic', $snapshot['variant']);
        $this->assertSame('Classic', $order->items->firstWhere('type', 'package_purchase')->fresh()->snapshot['variant']);
    }

    public function test_insufficient_funds_roll_back_every_financial_and_inventory_write(): void
    {
        $user = User::factory()->create(['balance' => '1']);
        $product = $this->product();
        $this->actingAs($user)->postJson('/api/v1/ru/cart', ['type' => 'product_purchase', 'product_id' => $product->id]);

        $this->postJson('/api/v1/ru/checkout', $this->checkoutData())->assertJsonValidationErrors('wallet');

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('pv_events', 0);
        $this->assertDatabaseCount('ledger_entries', 0);
        $this->assertDatabaseCount('outbox_events', 0);
        $this->assertSame('1.00', $user->fresh()->balance);
        $this->assertDatabaseHas('product_regions', ['product_id' => $product->id, 'stock' => 10]);
    }

    public function test_upgrade_uses_current_catalog_difference_additional_stock_and_original_start(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-14', 'Asia/Tashkent'));
        $user = User::factory()->create(['balance' => '1000']);
        $source = PackageVariant::factory()->create();
        $product = $this->product();
        $additional = $this->product();
        $source->products()->attach($product, ['quantity' => 1]);
        $target = PackageVariant::factory()->for(Package::factory()->state(['program' => 'C', 'pv' => '500', 'activity_periods' => 15, 'prices' => ['UZ' => '400.00', 'KZ' => '400.00']]))->create();
        $rule = PackageUpgradeRule::factory()->create(['source_variant_id' => $source->id, 'target_variant_id' => $target->id]);
        $rule->products()->attach($additional, ['quantity' => 1]);
        $this->actingAs($user)->postJson('/api/v1/ru/cart', ['type' => 'package_purchase', 'package_variant_id' => $source->id]);
        $this->postJson('/api/v1/ru/checkout', $this->checkoutData())->assertSuccessful();
        $entitlement = PackageEntitlement::sole();
        $start = $entitlement->start_period_id;
        $source->package->update(['prices' => ['UZ' => '130.00', 'KZ' => '130.00']]);
        $this->travelTo(CarbonImmutable::parse('2027-02-08 12:00', 'Asia/Tashkent'));
        $this->getJson('/api/v1/ru/packages/'.$target->package->slug.'/upgrade')->assertOk()
            ->assertJsonPath('options.0.unitsTotal', '270.00')
            ->assertJsonPath('options.0.contents.0.name', $additional->translations['ru']['name']);
        $this->postJson('/api/v1/ru/cart', ['type' => 'package_upgrade', 'upgrade_rule_id' => $rule->id, 'entitlement_id' => $entitlement->id])->assertSuccessful();
        $this->postJson('/api/v1/ru/checkout', $this->checkoutData())->assertSuccessful();

        $order = Order::where('type', 'package_upgrade')->sole();
        $this->assertSame('270.00', $order->total);
        $this->assertSame('250.00', $order->pv);
        $this->assertSame($start, $entitlement->fresh()->start_period_id);
        // The upgraded program keeps the original purchase date and runs the target's 15 months from it.
        $this->assertSame('2028-02-14 00:00', $entitlement->fresh()->expires_at->setTimezone('Asia/Tashkent')->format('Y-m-d H:i'));
        $upgraded = UserProgram::where('user_id', $user->id)->where('program', 'C')->sole();
        $this->assertSame(['2027-02-08 12:00', '2028-02-14 00:00'], [$upgraded->activated_at->setTimezone('Asia/Tashkent')->format('Y-m-d H:i'), $upgraded->expires_at->setTimezone('Asia/Tashkent')->format('Y-m-d H:i')]);
        $this->assertDatabaseHas('product_regions', ['product_id' => $product->id, 'stock' => 9]);
        $this->assertDatabaseHas('product_regions', ['product_id' => $additional->id, 'stock' => 9]);
        $this->postJson('/api/v1/ru/cart', ['type' => 'package_upgrade', 'upgrade_rule_id' => $rule->id, 'entitlement_id' => $entitlement->id])->assertUnprocessable();
    }

    public function test_b_and_c_packages_use_public_catalog_and_variant_selection_and_cart_quantities_update_totals(): void
    {
        $user = User::factory()->create();
        $first = $this->product();
        $second = $this->product(pv: 25, price: '25.00');
        $b = PackageVariant::factory()->for($this->program('pro', ['name' => 'Starter B']))->create();
        $b->products()->attach($first, ['quantity' => 1]);
        $elite = $this->program('elite', ['name' => 'Premium C', 'pv' => '500', 'activity_periods' => 15]);
        $c = PackageVariant::factory()->for($elite)->create(['name' => 'Classic C']);
        $c->products()->attach($first, ['quantity' => 1]);
        $alternate = PackageVariant::factory()->create(['package_id' => $c->package_id, 'name' => 'Alternative C']);
        $alternate->products()->attach($second, ['quantity' => 3]);
        $this->getJson('/api/v1/catalog')->assertOk()->assertOk()
            ->assertJsonPath('programs.0.code', 'pro')
            ->assertJsonPath('programs.1.code', 'elite');
        $this->getJson('/api/v1/catalog/programs/elite')->assertOk()
            ->assertJsonPath('variants.0.name', 'Classic C')
            ->assertJsonPath('variants.1.name', 'Alternative C');
        $this->getJson('/api/v1/catalog/programs/elite/variants/'.$alternate->id)->assertOk()->assertOk()
            ->assertJsonPath('variant.name', 'Alternative C')
            ->assertJsonPath('variant.contents.0.name', $second->translations['ru']['name'])
            ->assertJsonPath('variant.contents.0.quantity', 3);
        $this->actingAs($user)->postJson('/api/v1/ru/cart', ['type' => 'product_purchase', 'product_id' => $second->id]);
        $item = CartItem::sole();
        $this->checkoutData();
        $this->patchJson('/api/v1/ru/cart/'.$item->id, ['quantity' => 3])->assertSuccessful();
        $this->getJson('/api/v1/ru/cart')->assertOk()
            ->assertJsonPath('quote.lines.0.unitsTotal', '75.00');
        $this->assertSame(3, $item->fresh()->quantity);
        $this->patchJson('/api/v1/ru/cart/'.$item->id, ['quantity' => 0])->assertSuccessful();
        $this->getJson('/api/v1/ru/cart')->assertOk()
            ->assertJsonCount(0, 'quote.lines');
        $this->assertDatabaseCount('cart_items', 0);
    }

    /** @return array{pro: PackageVariant, elite: PackageVariant, set: Product, additional: Product} */
    private function programSets(): array
    {
        $sets = ['set' => $this->product(), 'additional' => $this->product()];
        foreach (['pro' => ['400.00', '400', 10], 'elite' => ['500.00', '500', 15]] as $code => [$price, $pv, $months]) {
            $sets[$code] = PackageVariant::factory()->for($this->program($code, ['prices' => ['UZ' => $price, 'KZ' => $price], 'pv' => $pv, 'activity_periods' => $months]))->create();
            $sets[$code]->products()->attach($sets['set'], ['quantity' => 1]);
        }

        return $sets;
    }

    private function buyPackage(PackageVariant $variant, string $wallet = 'regular_balance'): Order
    {
        $this->postJson('/api/v1/ru/cart', ['type' => 'package_purchase', 'package_variant_id' => $variant->id])->assertSuccessful();
        $this->postJson('/api/v1/ru/checkout', [...$this->checkoutData(), 'wallet' => $wallet])->assertSuccessful();

        return Order::latest('id')->firstOrFail();
    }

    public function test_elite_is_sold_to_a_partner_on_a_running_pro_only_as_an_upgrade(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-24 12:00', 'Asia/Tashkent'));
        ['pro' => $pro, 'elite' => $elite, 'additional' => $additional] = $this->programSets();
        $user = User::factory()->create(['balance' => '1000']);
        $page = '/api/v1/catalog/programs/elite/variants/'.$elite->id;
        $this->actingAs($user)->getJson($page)->assertJsonPath('upgradeOnly', false)->assertJsonPath('upgrade', null)->assertJsonPath('notice', null);
        $this->buyPackage($pro);

        $this->getJson($page)->assertJsonPath('upgradeOnly', true)->assertJsonPath('upgrade', null);
        $this->postJson('/api/v1/ru/cart', ['type' => 'package_purchase', 'package_variant_id' => $elite->id])->assertJsonValidationErrors('package_variant_id');
        $this->assertDatabaseCount('cart_items', 0);

        $rule = PackageUpgradeRule::factory()->create(['source_variant_id' => $pro->id, 'target_variant_id' => $elite->id]);
        $rule->products()->attach($additional, ['quantity' => 2]);
        $this->getJson($page)->assertJsonPath('upgradeOnly', true)->assertJsonPath('upgrade.unitsTotal', '100.00')->assertJsonPath('upgrade.localTotal', '1000000.00')
            ->assertJsonPath('upgrade.points', '100.00')->assertJsonPath('upgrade.contents.0.quantity', 2);
        $order = $this->buyPackage($elite);

        $this->assertSame(['package_upgrade', '100.00', '100.00'], [$order->type, $order->total, $order->pv]);
        $this->assertSame('500.00', $user->fresh()->balance);
        $this->assertSame('C', PackageEntitlement::sole()->program);
        $this->assertSame('2028-03-24', UserProgram::where('user_id', $user->id)->where('program', 'C')->sole()->expires_at->setTimezone('Asia/Tashkent')->format('Y-m-d'));
    }

    public function test_an_elite_set_left_in_the_cart_is_not_sold_at_full_price_once_pro_is_running(): void
    {
        ['pro' => $pro, 'elite' => $elite, 'additional' => $additional] = $this->programSets();
        PackageUpgradeRule::factory()->create(['source_variant_id' => $pro->id, 'target_variant_id' => $elite->id])->products()->attach($additional, ['quantity' => 1]);
        $user = User::factory()->create(['balance' => '1000']);
        $this->actingAs($user);
        $this->buyPackage($pro);
        CartItem::factory()->create(['user_id' => $user->id, 'line_key' => 'package:'.$elite->id, 'type' => 'package_purchase', 'product_id' => null, 'package_variant_id' => $elite->id, 'quantity' => 1]);

        $this->getJson('/api/v1/ru/cart')->assertJsonPath('quote.available', false)->assertJsonPath('quote.lines.0.error', __('commerce.upgradeRequired', locale: 'ru'));
        $this->postJson('/api/v1/ru/checkout', $this->checkoutData())->assertJsonValidationErrors('items');
        $this->assertSame('600.00', $user->fresh()->balance);

        $this->postJson('/api/v1/ru/cart', ['type' => 'package_purchase', 'package_variant_id' => $elite->id])->assertSuccessful();
        $this->getJson('/api/v1/ru/cart')->assertJsonCount(1, 'quote.lines')->assertJsonPath('quote.lines.0.type', 'package_upgrade')->assertJsonPath('quote.total', '100.00');
    }

    public function test_buying_pro_again_warns_about_the_new_date_and_extends_the_package(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-24 12:00', 'Asia/Tashkent'));
        ['pro' => $pro] = $this->programSets();
        $user = User::factory()->create(['balance' => '1000']);
        $page = '/api/v1/catalog/programs/pro/variants/'.$pro->id;
        $this->actingAs($user);
        $this->buyPackage($pro);
        $this->travelTo(CarbonImmutable::parse('2027-02-10 12:00', 'Asia/Tashkent'));
        $message = 'У вас уже действует PRO до 24.10.2027. После оплаты пакет продлится до 10.12.2027.';

        $this->getJson($page)->assertJsonPath('notice', ['type' => 'extension', 'message' => $message]);
        $this->postJson('/api/v1/ru/cart', ['type' => 'package_purchase', 'package_variant_id' => $pro->id])->assertSuccessful();
        $this->getJson('/api/v1/ru/checkout')->assertJsonPath('quote.lines.0.notice.message', $message);
        $this->buyPackage($pro);

        $active = app(ProgramService::class)->activeProgram($user->id, now()->addSecond());
        $this->assertSame(['B', '2027-12-10'], [$active->program, $active->expires_at->setTimezone('Asia/Tashkent')->format('Y-m-d')]);
        // A shorter package than the running one does not promise more time.
        $pro->package->update(['activity_periods' => 1]);
        $this->getJson($page)->assertJsonPath('notice.message', 'У вас уже действует PRO до 10.12.2027. Новый пакет закончится раньше, поэтому срок не увеличится.');
    }

    public function test_buying_pro_on_a_running_elite_warns_and_downgrades_the_package(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-24 12:00', 'Asia/Tashkent'));
        ['pro' => $pro, 'elite' => $elite] = $this->programSets();
        $user = User::factory()->create(['balance' => '1000', 'gift_balance' => '1000']);
        $this->actingAs($user);
        $this->buyPackage($elite);
        $this->travelTo(CarbonImmutable::parse('2027-01-10 12:00', 'Asia/Tashkent'));

        $this->getJson('/api/v1/catalog/programs/pro/variants/'.$pro->id)->assertJsonPath('notice', ['type' => 'downgrade',
            'message' => 'У вас действует ELITE до 24.03.2028. После оплаты пакет понизится до PRO и будет действовать до 10.11.2027.']);
        // A set paid from the gift balance activates nothing, so it does not touch the package either.
        $this->buyPackage($pro, 'gift_balance');
        $this->assertSame('C', app(ProgramService::class)->activeProgram($user->id, now()->addSecond())->program);

        $this->buyPackage($pro);
        $active = app(ProgramService::class)->activeProgram($user->id, now()->addSecond());
        $this->assertSame(['B', '2027-11-10'], [$active->program, $active->expires_at->setTimezone('Asia/Tashkent')->format('Y-m-d')]);
        $this->assertTrue(UserProgram::where('user_id', $user->id)->where('program', 'C')->sole()->expires_at->equalTo($active->activated_at));
        $this->getJson('/api/v1/catalog/programs/elite/variants/'.$elite->id)->assertJsonPath('upgradeOnly', true);
    }
}
