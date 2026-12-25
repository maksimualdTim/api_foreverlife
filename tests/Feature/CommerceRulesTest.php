<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\BonusAccrual;
use App\Models\District;
use App\Models\Order;
use App\Models\Package;
use App\Models\PackageEntitlement;
use App\Models\PackageUpgradeRule;
use App\Models\PackageVariant;
use App\Models\Product;
use App\Models\Region;
use App\Models\User;
use App\Models\UserProgram;
use App\Services\ActivityPeriodService;
use App\Services\BonusSettlementService;
use App\Services\CartService;
use App\Services\OrderService;
use App\Services\ProgramService;
use App\Services\ProjectionService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\CommerceFixtures;
use Tests\TestCase;

final class CommerceRulesTest extends TestCase
{
    use CommerceFixtures;
    use LazilyRefreshDatabase;

    #[TestWith(['2026-12-07 23:59:59', '2026-11-08', '2026-12-08'])]
    #[TestWith(['2026-12-08 00:00:00', '2026-12-08', '2027-01-08'])]
    #[TestWith(['2028-02-29 23:59:59', '2028-02-08', '2028-03-08'])]
    public function test_periods_obey_tashkent_calendar_boundaries(string $now, string $start, string $end): void
    {
        $this->travelTo(CarbonImmutable::parse($now, 'Asia/Tashkent'));
        $period = app(ActivityPeriodService::class)->at();
        $this->assertSame($start.' 00:00:00', $period->starts_at->setTimezone('Asia/Tashkent')->format('Y-m-d H:i:s'));
        $this->assertSame($end.' 00:00:00', $period->ends_at->setTimezone('Asia/Tashkent')->format('Y-m-d H:i:s'));
    }

    #[TestWith(['B', 8, '2027-07-07 23:59'])]
    #[TestWith(['C', 15, '2028-02-07 23:59'])]
    public function test_package_program_runs_its_months_from_the_purchase_date_and_expires_exactly(string $program, int $duration, string $expiration): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-07 23:59:59', 'Asia/Tashkent'));
        $user = User::factory()->create(['balance' => '1000']);
        $product = $this->product();
        $variant = PackageVariant::factory()->for(Package::factory()->state(['program' => $program, 'activity_periods' => $duration]))->create();
        $variant->products()->attach($product, ['quantity' => 1]);
        app(CartService::class)->add($user, ['type' => 'package_purchase', 'package_variant_id' => $variant->id]);
        app(OrderService::class)->checkout($user, $this->checkoutData());
        $entitlement = PackageEntitlement::sole();
        $this->assertSame($expiration, $entitlement->expires_at->setTimezone('Asia/Tashkent')->format('Y-m-d H:i'));
        $activation = UserProgram::where('user_id', $user->id)->sole();
        $this->assertSame([$program, '2026-11-07 23:59:59', $expiration], [$activation->program, $activation->activated_at->setTimezone('Asia/Tashkent')->format('Y-m-d H:i:s'),
            $activation->expires_at->setTimezone('Asia/Tashkent')->format('Y-m-d H:i')]);
        $this->travelTo($entitlement->expires_at->subSecond());
        $period = app(ActivityPeriodService::class)->at();
        app(ProjectionService::class)->reconcile($period, [$user->id]);
        $this->assertDatabaseHas('user_period_activities', ['user_id' => $user->id, 'activity_period_id' => $period->id, 'is_active' => true, 'program' => $program, 'personal_pv' => '0']);
        $this->assertNull(app(ProgramService::class)->activeProgram($user->id, $entitlement->expires_at));
        $this->travelTo($entitlement->expires_at->addDay());
        $next = app(ActivityPeriodService::class)->at();
        app(ProjectionService::class)->reconcile($next, [$user->id]);
        $this->assertDatabaseHas('user_period_activities', ['user_id' => $user->id, 'activity_period_id' => $next->id, 'is_active' => false, 'program' => 'A']);
    }

    public function test_the_start_program_needs_twenty_five_pv_of_products_in_one_order_and_runs_one_month(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-17 14:30', 'Asia/Tashkent'));
        $user = User::factory()->create(['balance' => '1000']);
        [$ten, $fifteen] = [$this->product(pv: 10), $this->product(pv: 15)];
        $buy = function (Product ...$products) use ($user): Order {
            foreach ($products as $product) {
                app(CartService::class)->add($user, ['type' => 'product_purchase', 'product_id' => $product->id]);
            }

            return app(OrderService::class)->checkout($user, $this->checkoutData());
        };
        // Two orders of 10 and 15 PV give nothing: no program, no PV, no partner rank.
        foreach ([$buy($ten), $buy($fifteen)] as $order) {
            $this->assertSame('0.00', $order->fresh()->pv);
            $this->assertSame(['0.00', false], [$order->items->sole()->snapshot['granted_pv'], $order->items->sole()->snapshot['bonus_eligible']]);
        }
        app(ProjectionService::class)->reconcile(app(ActivityPeriodService::class)->at(), [$user->id]);
        $this->assertDatabaseCount('user_programs', 0);
        $this->assertDatabaseCount('pv_events', 0);
        $this->assertSame([-1, null], [$user->fresh()->current_rank, $user->fresh()->first_qualifying_period_id]);

        $this->assertSame('25.00', $buy($ten, $fifteen)->fresh()->pv);
        app(ProjectionService::class)->reconcile(app(ActivityPeriodService::class)->at(), [$user->id]);
        $this->assertDatabaseHas('user_period_activities', ['user_id' => $user->id, 'is_active' => true, 'personal_pv' => '25', 'cashback' => '7.50']);
        $this->assertSame(0, $user->fresh()->current_rank);
        // Once active, an order of any size counts, and it does not extend the program.
        $this->travel(1)->hours();
        $this->assertSame('10.00', $buy($ten)->fresh()->pv);
        $this->travel(-1)->hours();

        $program = UserProgram::where('user_id', $user->id)->sole();
        $this->assertSame(['A', '2026-11-17 14:30', '2026-12-17 14:30'], [$program->program,
            $program->activated_at->setTimezone('Asia/Tashkent')->format('Y-m-d H:i'), $program->expires_at->setTimezone('Asia/Tashkent')->format('Y-m-d H:i')]);
        $this->assertNotNull(app(ProgramService::class)->activeProgram($user->id, CarbonImmutable::parse('2026-12-17 14:29', 'Asia/Tashkent')));
        $this->assertNull(app(ProgramService::class)->activeProgram($user->id, CarbonImmutable::parse('2026-12-17 14:30', 'Asia/Tashkent')));
    }

    public function test_gift_package_creates_no_entitlement_pv_or_first_qualifying_period(): void
    {
        $user = User::factory()->create(['gift_balance' => '1000']);
        $product = $this->product();
        $variant = PackageVariant::factory()->create();
        $variant->products()->attach($product, ['quantity' => 1]);
        $this->actingAs($user)->postJson('/api/v1/ru/cart', ['type' => 'package_purchase', 'package_variant_id' => $variant->id]);
        $this->postJson('/api/v1/ru/checkout', [...$this->checkoutData(), 'wallet' => 'gift_balance'])->assertSuccessful();
        $period = app(ActivityPeriodService::class)->at();
        app(ProjectionService::class)->reconcile($period, [$user->id]);
        $this->assertDatabaseCount('package_entitlements', 0);
        $this->assertDatabaseCount('pv_events', 0);
        $this->assertNull($user->fresh()->first_qualifying_period_id);
        $this->assertDatabaseHas('user_period_activities', ['user_id' => $user->id, 'is_active' => false, 'cashback' => '0']);
        $this->assertSame('0.00', Order::sole()->pv);
        $this->assertSame('890.00', $user->fresh()->gift_balance);
    }

    public function test_invite_is_paid_once_on_the_referrals_first_package_while_the_sponsor_is_active(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-14', 'Asia/Tashkent'));
        $sponsor = User::factory()->create();
        $productFirst = User::factory()->create(['sponsor_id' => $sponsor->id]);
        $packageFirst = User::factory()->create(['sponsor_id' => $sponsor->id]);
        $giftFirst = User::factory()->create(['sponsor_id' => $sponsor->id, 'gift_balance' => '100']);
        $period = app(ActivityPeriodService::class)->at();

        // The sponsor has no active program yet, so this first package earns nothing, now or later.
        $this->pv($packageFirst, '250', package: 'B');
        app(ProjectionService::class)->reconcile($period, [$packageFirst->id]);
        $this->assertDatabaseHas('user_period_activities', ['user_id' => $sponsor->id, 'activity_period_id' => $period->id, 'is_active' => false, 'invite' => '0']);

        $this->travel(1)->minute();
        $this->pv($sponsor, '25');
        // Start program products and gift-balance orders do not trigger the invite bonus; the later first package does.
        $this->pv($productFirst, '25');
        $this->pv($productFirst, '500', package: 'C');
        app(CartService::class)->add($giftFirst, ['type' => 'product_purchase', 'product_id' => $this->product()->id]);
        app(OrderService::class)->checkout($giftFirst, [...$this->checkoutData(), 'wallet' => 'gift_balance']);
        $this->pv($giftFirst, '250', package: 'B');
        // Only the first package counts.
        $this->pv($giftFirst, '250', package: 'B');
        app(ProjectionService::class)->reconcile($period, [$sponsor->id, $packageFirst->id, $productFirst->id, $giftFirst->id]);
        $this->assertDatabaseHas('user_period_activities', ['user_id' => $sponsor->id, 'activity_period_id' => $period->id, 'is_active' => true, 'invite' => '60.00']);

        $this->travelTo(CarbonImmutable::parse('2026-10-16', 'Asia/Tashkent'));
        app(BonusSettlementService::class)->settle(CarbonImmutable::parse('2026-10-16', 'Asia/Tashkent'));
        $this->assertSame('60.00', $sponsor->fresh()->balance);
        $this->assertSame(2, BonusAccrual::where('type', 'invite')->count());

        $this->travelTo(CarbonImmutable::parse('2026-11-14', 'Asia/Tashkent'));
        $this->pv($sponsor, '25');
        $this->pv($packageFirst, '500', package: 'C');
        app(BonusSettlementService::class)->settle(CarbonImmutable::parse('2026-10-24', 'Asia/Tashkent'));
        app(BonusSettlementService::class)->settle(CarbonImmutable::parse('2026-11-08', 'Asia/Tashkent'));
        $next = app(ActivityPeriodService::class)->at();
        app(ProjectionService::class)->reconcile($next, [$sponsor->id, $packageFirst->id]);
        $this->assertDatabaseHas('user_period_activities', ['user_id' => $sponsor->id, 'activity_period_id' => $next->id, 'invite' => '0']);
        $this->assertSame(2, BonusAccrual::where('type', 'invite')->count());
        $this->assertSame('60.00', $sponsor->fresh()->balance);
    }

    public function test_delivery_rejects_foreign_country_or_unrelated_district_and_snapshots_valid_address(): void
    {
        $user = User::factory()->create(['balance' => '100']);
        $product = $this->product();
        $this->actingAs($user)->postJson('/api/v1/ru/cart', ['type' => 'product_purchase', 'product_id' => $product->id]);
        $region = Region::factory()->create();
        $district = District::factory()->for($region)->create();
        $data = [...$this->checkoutData($region), 'delivery_method' => 'delivery', 'district_id' => $district->id, 'address' => 'Street 12', 'postal_code' => '100000'];
        $this->postJson('/api/v1/ru/checkout', [...$data, 'district_id' => District::factory()->create()->id])->assertJsonValidationErrors('district_id');
        $this->postJson('/api/v1/ru/checkout', [...$data, 'region_id' => Region::factory()->create(['country' => 'KZ'])->id])->assertJsonValidationErrors('region_id');
        $this->postJson('/api/v1/ru/checkout', [...$data, 'address' => ''])->assertJsonValidationErrors('address');
        $this->assertDatabaseCount('orders', 0);
        $this->postJson('/api/v1/ru/checkout', $data)->assertSuccessful();
        $region->update(['name' => 'Changed']);
        $this->assertSame('Street 12', Order::sole()->delivery_snapshot['address']);
        $this->assertNotSame('Changed', Order::sole()->delivery_snapshot['region']);
    }

    public function test_kz_display_conversion_does_not_change_the_canonical_purchase_cost(): void
    {
        $user = User::factory()->create(['market' => 'KZ', 'phone' => '+77012345678', 'balance' => '4000']);
        $product = $this->product(price: '1000.01', market: 'kk');
        $this->actingAs($user)->postJson('/api/v1/kk/cart', ['type' => 'product_purchase', 'product_id' => $product->id, 'quantity' => 3]);
        $data = $this->checkoutData(Region::factory()->create(['country' => 'KZ']));
        DB::table('payment_settings')->where('id', 1)->update(['usd_kzt_rate' => '3']);
        $this->postJson('/api/v1/kk/checkout', $data)->assertSuccessful();
        $order = Order::with('items')->sole();
        $this->assertSame('3000.03', $order->total);
        $this->assertSame('999.97', $user->fresh()->balance);
        $this->assertSame('75.00', $order->pv);
        $this->assertSame('1000.010000', $order->items->sole()->converted_price);
        DB::table('payment_settings')->where('id', 1)->update(['usd_kzt_rate' => '100']);
        $product->regions()->update(['price' => '99']);
        $product->update(['sku' => 'NEW-SKU']);
        $this->assertSame('3.0000', $order->fresh()->exchange_rate);
        $this->assertSame('3000.03', $order->items->sole()->fresh()->original_price);
        $this->assertNotSame('NEW-SKU', $order->items->sole()->fresh()->sku);
    }

    public function test_unavailable_stock_in_mixed_cart_rolls_back_all_lines_and_private_pages_are_not_cached(): void
    {
        $user = User::factory()->create(['balance' => '1000']);
        $product = $this->product(stock: 2);
        $variant = PackageVariant::factory()->create();
        $variant->products()->attach($product, ['quantity' => 2]);
        $this->actingAs($user)->postJson('/api/v1/ru/cart', ['type' => 'product_purchase', 'product_id' => $product->id]);
        $this->postJson('/api/v1/ru/cart', ['type' => 'package_purchase', 'package_variant_id' => $variant->id]);
        $response = $this->getJson('/api/v1/ru/cart')->assertOk()->assertHeaderMissing('ETag')
            ->assertOk()
            ->assertJsonPath('quote.lines.0.error', __('commerce.stockInsufficient', [], 'ru'));
        $this->assertStringContainsString('private', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->postJson('/api/v1/ru/checkout', $this->checkoutData())->assertJsonValidationErrors('items');
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('outbox_events', 0);
        $this->assertSame('1000.00', $user->fresh()->balance);
        $this->assertDatabaseHas('product_regions', ['product_id' => $product->id, 'stock' => 2]);
    }

    public function test_cart_mutations_and_upgrade_entitlements_are_scoped_to_the_owner(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $product = $this->product();
        $item = app(CartService::class)->add($owner, ['type' => 'product_purchase', 'product_id' => $product->id]);
        $this->actingAs($other)->patchJson('/api/v1/ru/cart/'.$item->id, ['quantity' => 0])->assertNotFound();
        $this->assertDatabaseHas('cart_items', ['id' => $item->id, 'quantity' => 1]);
        $source = PackageVariant::factory()->create();
        $target = PackageVariant::factory()->for(Package::factory()->state(['program' => 'C', 'pv' => '500']))->create();
        $rule = PackageUpgradeRule::factory()->create(['source_variant_id' => $source->id, 'target_variant_id' => $target->id]);
        $entitlement = PackageEntitlement::factory()->create(['user_id' => $owner->id, 'package_variant_id' => $source->id]);
        $this->postJson('/api/v1/ru/cart', ['type' => 'package_upgrade', 'upgrade_rule_id' => $rule->id, 'entitlement_id' => $entitlement->id])->assertNotFound();
        $this->assertDatabaseCount('orders', 1);
    }

    public function test_gift_balance_cannot_be_transferred_or_converted_to_regular_funds(): void
    {
        $user = User::factory()->create(['balance' => '0', 'gift_balance' => '100']);
        $receiver = User::factory()->create();
        $this->actingAs($user)->postJson('/api/v1/balance/transfers', ['wallet' => 'gift_balance', 'recipient_id' => $receiver->id, 'amount' => '10.00', 'request_id' => (string) Str::uuid()])->assertJsonValidationErrors('wallet');
        $this->assertSame('100.00', $user->fresh()->gift_balance);
        $this->assertSame('0.00', $user->fresh()->balance);
        $this->assertSame('0.00', $receiver->fresh()->balance);
        $this->assertDatabaseCount('ledger_transactions', 0);
    }
}
