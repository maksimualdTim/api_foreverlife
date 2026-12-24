<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\BinaryTreeNode;
use App\Models\BonusSettlement;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Package;
use App\Models\PackageEntitlement;
use App\Models\PackageUpgradeRule;
use App\Models\PackageVariant;
use App\Models\Product;
use App\Models\ProductRegion;
use App\Models\PvEvent;
use App\Models\Region;
use App\Models\User;
use App\Models\UserProgram;
use App\Services\ActivityPeriodService;
use App\Services\BonusSettlementService;
use App\Services\CartService;
use App\Services\OrderService;
use App\Services\ProgramService;
use App\Services\ProjectionService;
use App\Services\StepVolumeService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

final class MlmPropagationTest extends TestCase
{
    use LazilyRefreshDatabase;

    private function pv(User $user, string $amount, bool $upgrade = false): void
    {
        $period = app(ActivityPeriodService::class)->at();
        $order = Order::factory()->create(['user_id' => $user->id, 'activity_period_id' => $period->id]);
        $item = OrderItem::factory()->create(['order_id' => $order->id, 'pv' => $amount, 'type' => $upgrade ? 'package_upgrade' : 'product_purchase']);
        $event = PvEvent::factory()->create(['user_id' => $user->id, 'order_item_id' => $item->id, 'activity_period_id' => $period->id, 'amount' => $amount, 'is_upgrade' => $upgrade, 'occurred_at' => now()]);
        DB::transaction(function () use ($user, $event): void {
            app(ProgramService::class)->activateStartProgram($user, now());
            app(StepVolumeService::class)->credit([$event]);
        });
    }

    public function test_volume_reaches_only_active_receivers_and_the_step_bonus_is_paid_cumulatively_on_each_accrual_date(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-14', 'Asia/Tashkent'));
        $root = User::factory()->create();
        $middle = User::factory()->create();
        $leaf = User::factory()->create();
        $right = User::factory()->create();
        BinaryTreeNode::create(['user_id' => $root->id]);
        BinaryTreeNode::create(['user_id' => $middle->id, 'parent_user_id' => $root->id, 'position' => 'left']);
        BinaryTreeNode::create(['user_id' => $leaf->id, 'parent_user_id' => $middle->id, 'position' => 'right']);
        BinaryTreeNode::create(['user_id' => $right->id, 'parent_user_id' => $root->id, 'position' => 'right']);
        $this->pv($leaf, '250');
        $this->pv($right, '300');
        $period = app(ActivityPeriodService::class)->at();

        app(ProjectionService::class)->reconcile($period, [$leaf->id, $right->id]);

        // The inactive root and middle receive neither rank nor step volume.
        $this->assertDatabaseCount('binary_tree_volumes', 0);
        $this->assertDatabaseHas('user_period_activities', ['user_id' => $root->id, 'is_active' => false, 'left_pv' => '0', 'right_pv' => '0', 'binary' => '0']);

        $this->travel(1)->hour();
        $this->pv($root, '25');
        $this->travel(1)->hour();
        $this->pv($leaf, '100');
        $this->pv($right, '100');
        app(ProjectionService::class)->reconcile($period, [$leaf->id, $right->id, $root->id]);
        // Becoming active brings back nothing of the earlier 250 and 300.
        $this->assertDatabaseHas('binary_tree_volumes', ['user_id' => $root->id, 'left_volume_with_upgrade' => '100', 'right_volume_with_upgrade' => '100', 'step_left_volume' => '100', 'step_right_volume' => '100', 'step_paid_volume' => '0']);
        $this->assertDatabaseMissing('binary_tree_volumes', ['user_id' => $middle->id]);
        $this->assertDatabaseHas('user_period_activities', ['user_id' => $root->id, 'is_active' => true, 'binary' => '8.00']);
        $this->assertSame('0.00', $root->fresh()->balance);

        config(['services.telegram.bot_token' => 'test', 'services.telegram.transfers_chat_id' => '-123']);
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/bottest/sendMessage' => Http::response(['ok' => true])]);
        $this->travelTo(CarbonImmutable::parse('2026-10-16', 'Asia/Tashkent'));
        app(BonusSettlementService::class)->settle(now());
        $this->assertSame('8.00', $root->fresh()->balance);
        $this->assertSame('0.00', $root->fresh()->gift_balance);
        $this->assertDatabaseHas('binary_tree_volumes', ['user_id' => $root->id, 'step_paid_volume' => '100']);

        // The stronger leg's unmatched volume is kept; only the newly matched volume is paid.
        $this->travel(1)->hour();
        $this->pv($leaf, '50');
        $this->pv($right, '80');
        $this->travelTo(CarbonImmutable::parse('2026-10-24', 'Asia/Tashkent'));
        app(BonusSettlementService::class)->settle(now());
        $this->assertSame('12.00', $root->fresh()->balance);
        $this->assertDatabaseHas('binary_tree_volumes', ['user_id' => $root->id, 'step_left_volume' => '150', 'step_right_volume' => '180', 'step_paid_volume' => '150']);
        $this->assertSame('0.00', $middle->fresh()->balance);

        // The gift bonus is accrued only on the 8th, for the previous 8th-to-8th window.
        $this->assertSame('0.00', $root->fresh()->gift_balance);
        $this->travelTo(CarbonImmutable::parse('2026-11-08', 'Asia/Tashkent'));
        app(BonusSettlementService::class)->settle(now());
        $this->assertSame('12.00', $root->fresh()->balance);
        $this->assertSame('7.50', $root->fresh()->gift_balance);
        $this->assertSame('settled', $period->fresh()->status);
        $this->assertSame(3, BonusSettlement::whereNotNull('completed_at')->count());
        Http::assertSentCount(6);
    }

    public function test_activation_reconciles_all_twenty_five_pv_once_and_upgrade_only_changes_with_upgrade_stream(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-14', 'Asia/Tashkent'));
        $root = User::factory()->create();
        User::factory()->count(2)->create(['sponsor_id' => $root->id, 'current_rank' => 0]);
        $middle = User::factory()->create();
        $leaf = User::factory()->create();
        UserProgram::factory()->createMany([['user_id' => $root->id], ['user_id' => $middle->id]]);
        BinaryTreeNode::create(['user_id' => $root->id]);
        BinaryTreeNode::create(['user_id' => $middle->id, 'parent_user_id' => $root->id, 'position' => 'left']);
        BinaryTreeNode::create(['user_id' => $leaf->id, 'parent_user_id' => $middle->id, 'position' => 'left']);
        DB::table('binary_tree_volumes')->insert(['user_id' => $root->id, 'left_volume_with_upgrade' => '2000', 'right_volume_with_upgrade' => '2000', 'left_volume_without_upgrade' => '1000', 'right_volume_without_upgrade' => '1000']);
        $period = app(ActivityPeriodService::class)->at();
        $this->pv($leaf, '15');
        app(ProjectionService::class)->reconcile($period, [$leaf->id]);
        $this->assertDatabaseHas('binary_tree_volumes', ['user_id' => $root->id, 'left_volume_with_upgrade' => '2000']);
        $this->pv($leaf, '10');
        app(ProjectionService::class)->reconcile($period, [$leaf->id]);
        app(ProjectionService::class)->reconcile($period, [$leaf->id]);
        $this->assertDatabaseHas('binary_tree_volumes', ['user_id' => $root->id, 'left_volume_with_upgrade' => '2025', 'left_volume_without_upgrade' => '1025']);
        $this->assertSame(1, $root->fresh()->current_rank);
        $this->pv($leaf, '250', true);
        app(ProjectionService::class)->reconcile($period, [$leaf->id]);
        app(ProjectionService::class)->reconcile($period, [$leaf->id]);
        $this->assertDatabaseHas('binary_tree_volumes', ['user_id' => $root->id, 'left_volume_with_upgrade' => '2275', 'left_volume_without_upgrade' => '1025']);
        $this->assertDatabaseHas('user_period_activities', ['user_id' => $root->id, 'left_pv' => '275', 'left_pv_without_upgrade' => '25']);
        $this->assertDatabaseHas('rank_volume_baselines', ['user_id' => $root->id, 'left_volume_with_upgrade' => '2000']);
        $this->assertDatabaseCount('volume_contributions', 2);
    }

    public function test_real_upgrade_passes_by_inactive_ancestors_updates_the_rank_of_active_ones_and_leaves_ordinary_stream_unchanged(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-14', 'Asia/Tashkent'));
        $root = User::factory()->create();
        User::factory()->count(2)->create(['sponsor_id' => $root->id, 'current_rank' => 0]);
        $middle = User::factory()->create();
        $leaf = User::factory()->create(['balance' => '1000']);
        $unrelated = User::factory()->create();
        UserProgram::factory()->create(['user_id' => $root->id]);
        BinaryTreeNode::create(['user_id' => $root->id]);
        BinaryTreeNode::create(['user_id' => $middle->id, 'parent_user_id' => $root->id, 'position' => 'left']);
        BinaryTreeNode::create(['user_id' => $leaf->id, 'parent_user_id' => $middle->id, 'position' => 'right']);
        DB::table('binary_tree_volumes')->insert(['user_id' => $root->id, 'left_volume_with_upgrade' => '1700', 'right_volume_with_upgrade' => '2000', 'left_volume_without_upgrade' => '900', 'right_volume_without_upgrade' => '1000']);
        $product = Product::factory()->has(ProductRegion::factory()->state(['region' => 'uz', 'stock' => 10]), 'regions')->create();
        $source = PackageVariant::factory()->create();
        $source->products()->attach($product, ['quantity' => 1]);
        $target = PackageVariant::factory()->for(Package::factory()->state(['program' => 'C', 'pv' => '500', 'activity_periods' => 15, 'prices' => ['UZ' => '400.00']]))->create();
        $rule = PackageUpgradeRule::factory()->create(['source_variant_id' => $source->id, 'target_variant_id' => $target->id]);
        $rule->products()->attach($product, ['quantity' => 1]);
        DB::table('payment_settings')->where('id', 1)->update(['usd_uzs_rate' => '10000']);
        $data = ['wallet' => 'regular_balance', 'delivery_method' => 'office_pickup', 'region_id' => Region::factory()->create()->id];
        $cart = app(CartService::class);
        $orders = app(OrderService::class);
        $cart->add($leaf, ['type' => 'package_purchase', 'package_variant_id' => $source->id]);
        $orders->checkout($leaf, [...$data, 'idempotency_key' => (string) Str::uuid()]);
        $period = app(ActivityPeriodService::class)->at();
        app(ProjectionService::class)->reconcile($period, [$leaf->id]);
        $this->assertSame(-1, $root->fresh()->current_rank);
        $cart->add($leaf, ['type' => 'package_upgrade', 'upgrade_rule_id' => $rule->id, 'entitlement_id' => PackageEntitlement::sole()->id]);
        $this->actingAs($leaf)->postJson('/api/v1/ru/checkout', [...$data, 'wallet' => 'gift_balance', 'idempotency_key' => (string) Str::uuid()])->assertJsonValidationErrors('wallet');
        $orders->checkout($leaf, [...$data, 'idempotency_key' => (string) Str::uuid()]);
        app(ProjectionService::class)->reconcile($period, [$leaf->id]);
        app(ProjectionService::class)->reconcile($period, [$leaf->id]);
        $this->assertDatabaseHas('binary_tree_volumes', ['user_id' => $root->id, 'left_volume_with_upgrade' => '2200', 'left_volume_without_upgrade' => '1150']);
        $this->assertDatabaseHas('user_period_activities', ['user_id' => $root->id, 'is_active' => true, 'left_pv' => '500', 'left_pv_without_upgrade' => '250', 'binary' => '0']);
        $this->assertDatabaseMissing('binary_tree_volumes', ['user_id' => $middle->id]);
        $this->assertDatabaseHas('user_period_activities', ['user_id' => $middle->id, 'is_active' => false, 'right_pv' => '0']);
        $this->assertSame(1, $root->fresh()->current_rank);
        $this->assertDatabaseMissing('user_period_activities', ['user_id' => $unrelated->id]);
        $this->assertSame('600.00', $leaf->fresh()->balance);
        $this->assertSame('0.00', $root->fresh()->balance);
    }

    public function test_step_bonus_pays_twelve_percent_for_programs_b_and_c_regardless_of_child_programs(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-14', 'Asia/Tashkent'));
        $program = function (User $user, string $program): void {
            $order = Order::factory()->create(['user_id' => $user->id]);
            $item = OrderItem::factory()->create(['order_id' => $order->id, 'type' => 'package_purchase', 'snapshot' => ['program' => $program, 'expires_at' => '2027-06-08T00:00:00+05:00']]);
            UserProgram::factory()->create(['user_id' => $user->id, 'program' => $program, 'activated_at' => now(), 'expires_at' => '2027-06-08T00:00:00+05:00', 'order_item_id' => $item->id]);
        };
        [$root, $left, $leftLeft, $leftRight, $right, $rightLeft, $rightRight] = User::factory()->count(7)->create()->all();
        BinaryTreeNode::create(['user_id' => $root->id]);
        BinaryTreeNode::create(['user_id' => $left->id, 'parent_user_id' => $root->id, 'position' => 'left']);
        BinaryTreeNode::create(['user_id' => $leftLeft->id, 'parent_user_id' => $left->id, 'position' => 'left']);
        BinaryTreeNode::create(['user_id' => $leftRight->id, 'parent_user_id' => $left->id, 'position' => 'right']);
        BinaryTreeNode::create(['user_id' => $right->id, 'parent_user_id' => $root->id, 'position' => 'right']);
        BinaryTreeNode::create(['user_id' => $rightLeft->id, 'parent_user_id' => $right->id, 'position' => 'left']);
        BinaryTreeNode::create(['user_id' => $rightRight->id, 'parent_user_id' => $right->id, 'position' => 'right']);
        $program($root, 'B');
        $program($left, 'B');
        $program($right, 'C');
        $program($rightLeft, 'C');
        $this->pv($root, '25');
        $this->pv($left, '25');
        $this->pv($leftLeft, '1000');
        $this->pv($leftRight, '50');
        $this->pv($right, '25');
        $this->pv($rightLeft, '300');
        $this->pv($rightRight, '100');
        $period = app(ActivityPeriodService::class)->at();

        app(ProjectionService::class)->reconcile($period, [$root->id, $left->id, $leftLeft->id, $leftRight->id, $right->id, $rightLeft->id, $rightRight->id]);

        $this->assertDatabaseHas('user_period_activities', ['user_id' => $root->id, 'right_pv' => '425', 'binary' => '51.00']);
        $this->assertDatabaseHas('user_period_activities', ['user_id' => $left->id, 'right_pv' => '50', 'binary' => '6.00']);
        $this->assertDatabaseHas('user_period_activities', ['user_id' => $right->id, 'right_pv' => '100', 'binary' => '12.00']);
    }
}
