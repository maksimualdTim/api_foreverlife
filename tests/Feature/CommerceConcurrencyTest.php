<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\BinaryTreeNode;
use App\Models\Order;
use App\Models\Package;
use App\Models\PackageEntitlement;
use App\Models\PackageUpgradeRule;
use App\Models\PackageVariant;
use App\Models\User;
use App\Services\ActivityPeriodService;
use App\Services\CartService;
use App\Services\OrderService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Process\Process;
use Tests\Support\CommerceFixtures;
use Tests\TestCase;

final class CommerceConcurrencyTest extends TestCase
{
    use CommerceFixtures;
    use DatabaseMigrations;

    #[TestWith(['stock'])]
    #[TestWith(['replay'])]
    #[TestWith(['wallet'])]
    public function test_parallel_checkout_does_not_oversell_overspend_or_duplicate_orders(string $scenario): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-14', 'Asia/Tashkent'));
        $first = User::factory()->create(['balance' => '25']);
        $second = $scenario === 'stock' ? User::factory()->create(['balance' => '25']) : $first;
        $product = $this->product(stock: $scenario === 'stock' ? 1 : 10);
        app(CartService::class)->add($first, ['type' => 'product_purchase', 'product_id' => $product->id]);
        if ($first->id !== $second->id) {
            app(CartService::class)->add($second, ['type' => 'product_purchase', 'product_id' => $product->id]);
        }
        $data = $this->checkoutData();

        $results = $this->parallel([
            ['action' => 'checkout', 'user' => $first->id, 'data' => $data],
            ['action' => 'checkout', 'user' => $second->id, 'data' => [...$data, 'idempotency_key' => $scenario === 'replay' ? $data['idempotency_key'] : (string) Str::uuid()]],
        ]);

        $this->assertEqualsCanonicalizing($scenario === 'replay' ? ['posted', 'posted'] : ['posted', 'rejected'], array_column($results, 'status'));
        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('ledger_transactions', 1);
        $this->assertDatabaseCount('pv_events', 1);
        $this->assertDatabaseCount('outbox_events', 2);
        $this->assertSame('0.00', DB::table('ledger_entries')->sum('amount'));
        $this->assertDatabaseHas('product_regions', ['product_id' => $product->id, 'stock' => $scenario === 'stock' ? 0 : 9]);
        $this->assertSame('0.00', Order::sole()->user->balance);
        if ($scenario === 'replay') {
            $this->assertSame($results[0]['id'], $results[1]['id']);
        }
    }

    public function test_parallel_upgrade_is_applied_once(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-14', 'Asia/Tashkent'));
        $user = User::factory()->create(['balance' => '1000']);
        $source = PackageVariant::factory()->create();
        $product = $this->product();
        $source->products()->attach($product, ['quantity' => 1]);
        $target = PackageVariant::factory()->for(Package::factory()->state(['program' => 'C', 'pv' => '500', 'activity_periods' => 15, 'prices' => ['UZ' => '400.00']]))->create();
        $rule = PackageUpgradeRule::factory()->create(['source_variant_id' => $source->id, 'target_variant_id' => $target->id]);
        $rule->products()->attach($product, ['quantity' => 1]);
        app(CartService::class)->add($user, ['type' => 'package_purchase', 'package_variant_id' => $source->id]);
        app(OrderService::class)->checkout($user, $this->checkoutData());
        app(CartService::class)->add($user, ['type' => 'package_upgrade', 'upgrade_rule_id' => $rule->id, 'entitlement_id' => PackageEntitlement::sole()->id]);
        $data = $this->checkoutData();

        $results = $this->parallel([
            ['action' => 'checkout', 'user' => $user->id, 'data' => $data],
            ['action' => 'checkout', 'user' => $user->id, 'data' => [...$data, 'idempotency_key' => (string) Str::uuid()]],
        ]);

        $this->assertEqualsCanonicalizing(['posted', 'rejected'], array_column($results, 'status'));
        $this->assertSame(1, Order::where('type', 'package_upgrade')->count());
        $this->assertDatabaseCount('package_entitlements', 1);
        $this->assertSame('C', PackageEntitlement::sole()->program);
        $this->assertSame('600.00', $user->fresh()->balance);
        $this->assertDatabaseHas('product_regions', ['product_id' => $product->id, 'stock' => 8]);
    }

    public function test_two_partners_cannot_take_the_same_tree_slot(): void
    {
        $actor = User::factory()->create();
        BinaryTreeNode::create(['user_id' => $actor->id]);
        $partners = User::factory()->count(2)->create(['sponsor_id' => $actor->id]);
        $results = $this->parallel($partners->map(fn (User $partner): array => ['action' => 'placement', 'user' => $actor->id, 'partner' => $partner->public_id, 'parent' => $actor->public_id])->all());
        $this->assertEqualsCanonicalizing(['posted', 'rejected'], array_column($results, 'status'));
        $this->assertDatabaseCount('binary_tree_nodes', 2);
        $this->assertSame(1, BinaryTreeNode::where('parent_user_id', $actor->id)->where('position', 'left')->count());
    }

    public function test_parallel_projection_is_idempotent_and_parallel_settlement_pays_once(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-09-14', 'Asia/Tashkent'));
        $root = User::factory()->create();
        $leaf = User::factory()->create(['sponsor_id' => $root->id]);
        BinaryTreeNode::create(['user_id' => $root->id]);
        BinaryTreeNode::create(['user_id' => $leaf->id, 'parent_user_id' => $root->id, 'position' => 'left']);
        $this->pv($root, '25');
        $this->pv($leaf, '25', package: 'B');
        $period = app(ActivityPeriodService::class)->at();
        $this->parallel(array_fill(0, 2, ['action' => 'projection', 'user' => $leaf->id, 'period' => $period->id]));
        $this->assertDatabaseCount('volume_contributions', 1);
        $this->assertDatabaseHas('binary_tree_volumes', ['user_id' => $root->id, 'left_volume_with_upgrade' => '25']);
        $this->travelTo(CarbonImmutable::parse('2026-10-08', 'Asia/Tashkent'));

        $this->parallel(array_fill(0, 2, ['action' => 'settlement', 'run_at' => now()->toISOString()]));

        $this->assertDatabaseCount('bonus_settlements', 1);
        $this->assertDatabaseCount('bonus_payouts', 3);
        $this->assertDatabaseCount('ledger_transactions', 3);
        $this->assertDatabaseCount('notifications', 3);
        $this->assertSame('7.50', $root->fresh()->gift_balance);
        $this->assertSame('2.00', $root->fresh()->balance);
        $this->assertSame('7.50', $leaf->fresh()->gift_balance);
        $this->assertSame('0.00', DB::table('ledger_entries')->sum('amount'));
    }

    /** @param array<array<string,mixed>> $inputs
     * @return array<array<string,mixed>>
     */
    private function parallel(array $inputs): array
    {
        $barrier = tempnam(sys_get_temp_dir(), 'commerce-test-');
        unlink($barrier);
        $workers = [];
        try {
            foreach ($inputs as $index => $input) {
                $input += ['connection' => config('database.connections.pgsql'), 'barrier' => $barrier, 'worker' => $index, 'now' => now()->toISOString()];
                $process = new Process([PHP_BINARY, base_path('tests/Support/commerce-worker.php')], base_path(), input: json_encode($input, JSON_THROW_ON_ERROR), timeout: 25);
                $process->start();
                $workers[] = $process;
            }
            $deadline = microtime(true) + 15;
            while (! is_file($barrier.'.0') || ! is_file($barrier.'.1')) {
                if (microtime(true) > $deadline) {
                    $this->fail('Workers did not reach the synchronization barrier.');
                }
                usleep(1000);
            }
            touch($barrier);
            $results = [];
            foreach ($workers as $worker) {
                $worker->wait();
                $this->assertTrue($worker->isSuccessful(), $worker->getErrorOutput());
                $results[] = json_decode($worker->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            }

            return $results;
        } finally {
            foreach ($workers as $worker) {
                if ($worker->isRunning()) {
                    $worker->stop();
                }
            }
            foreach ([$barrier, $barrier.'.0', $barrier.'.1'] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
    }
}
