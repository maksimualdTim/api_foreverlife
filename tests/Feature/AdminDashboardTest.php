<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use App\Models\UserProgram;
use App\Services\ActivityPeriodService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class AdminDashboardTest extends TestCase
{
    use LazilyRefreshDatabase;

    private int $legacyId = 0;

    /** Office wall time as UTC. */
    private function tashkent(string $time): CarbonImmutable
    {
        return CarbonImmutable::parse($time, 'Asia/Tashkent')->utc();
    }

    /** @param array<string, mixed> $snapshot */
    private function sale(User $user, string $type, string $amount, string $at, array $snapshot = [], string $wallet = 'regular_balance', int $quantity = 1, string $pv = '25'): void
    {
        $time = $this->tashkent($at);
        $order = Order::factory()->create(['user_id' => $user->id, 'type' => $type, 'wallet' => $wallet, 'market' => $user->market, 'total' => $amount, 'original_total' => $amount,
            'activity_period_id' => app(ActivityPeriodService::class)->at($time)->id, 'created_at' => $time, 'converted_at' => $time]);
        OrderItem::factory()->create(['order_id' => $order->id, 'type' => $type, 'quantity' => $quantity, 'line_total' => $amount, 'pv' => $pv, 'snapshot' => $snapshot]);
    }

    private function entry(string $source, string $amount, string $at): void
    {
        DB::table('legacy_report_entries')->insert(['market' => 'UZ', 'source' => $source, 'legacy_id' => ++$this->legacyId, 'kind' => 'turnover', 'amount' => $amount, 'occurred_at' => $this->tashkent($at)]);
    }

    public function test_the_dashboard_is_for_administrators_only(): void
    {
        $this->getJson('/api/v1/admin/dashboard')->assertUnauthorized();
        foreach (['partner', 'manager', 'accountant'] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role]))->getJson('/api/v1/admin/dashboard')->assertForbidden();
        }
    }

    public function test_an_empty_history_reports_zeros_for_every_program(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']))->getJson('/api/v1/admin/dashboard')->assertOk()
            ->assertJsonPath('programs.*.code', ['start', 'pro', 'elite', 'other'])
            ->assertJsonPath('start_activations', ['count' => 0, 'amount' => '0.00'])
            ->assertJsonPath('totals.turnover', '0.00');
    }

    public function test_sales_are_grouped_by_program_and_add_up_to_the_statistics_turnover(): void
    {
        $this->travelTo($this->tashkent('2026-12-19 12:00'));
        $partner = User::factory()->create(['market' => 'UZ']);
        $this->sale($partner, 'package_purchase', '200.00', '2026-12-02 10:00', ['program' => 'B']);
        $this->sale($partner, 'package_upgrade', '250.00', '2026-12-03 10:00', ['program' => 'C']);
        $this->sale($partner, 'package_purchase', '110.00', '2026-12-04 10:00', ['legacy' => true, 'legacy_package_id' => 1, 'program' => null]);
        $this->sale($partner, 'package_purchase', '300.00', '2026-12-05 10:00', ['legacy' => true, 'legacy_package_id' => 2, 'program' => null]);
        $this->sale($partner, 'product_purchase', '40.00', '2026-12-06 10:00', quantity: 3);
        $this->sale($partner, 'product_purchase', '15.00', '2026-12-06 11:00', wallet: 'gift_balance', pv: '0');
        $this->entry('fp_order', '30.00', '2026-12-07 10:00');
        $this->entry('fp_adjust', '5.00', '2026-12-07 10:00');
        $this->entry('service_fee', '8.00', '2026-12-07 10:00');

        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $turnover = $this->getJson('/api/v1/admin/reports/statistics?year=2026')->assertOk()->json('totals.turnover');
        $this->getJson('/api/v1/admin/dashboard')->assertOk()
            ->assertJsonPath('programs.0', ['code' => 'start', 'purchases' => ['count' => 1, 'amount' => '110.00'], 'upgrades' => ['count' => 0, 'amount' => '0.00'], 'total' => '110.00'])
            ->assertJsonPath('programs.1.purchases', ['count' => 1, 'amount' => '200.00'])
            ->assertJsonPath('programs.2.upgrades', ['count' => 1, 'amount' => '250.00'])
            ->assertJsonPath('programs.3.total', '300.00')
            ->assertJsonPath('products.regular', ['orders' => 1, 'quantity' => 3, 'amount' => '40.00'])
            ->assertJsonPath('products.gift.amount', '15.00')
            ->assertJsonPath('forever_plus', ['count' => 1, 'amount' => '35.00'])
            ->assertJsonPath('fees', ['count' => 1, 'amount' => '8.00'])
            ->assertJsonPath('gift_orders', ['count' => 1, 'amount' => '15.00'])
            ->assertJsonPath('totals.programs', '860.00')
            ->assertJsonPath('totals.turnover', '943.00');
        $this->assertSame('943.00', $turnover);
    }

    public function test_start_counts_the_products_that_activated_it(): void
    {
        $partner = User::factory()->create(['market' => 'KZ']);
        $program = fn (string $letter, string $from, string $to) => UserProgram::factory()->create(['user_id' => $partner->id, 'program' => $letter,
            'activated_at' => $this->tashkent($from), 'expires_at' => $this->tashkent($to), 'order_item_id' => null]);
        // Bought while the previous Start was running: does not count towards the next one.
        $program('A', '2026-10-01 10:00', '2026-11-01 10:00');
        $this->sale($partner, 'product_purchase', '99.00', '2026-10-20 10:00');
        $this->sale($partner, 'product_purchase', '12.00', '2026-11-20 10:00', pv: '10');
        $this->sale($partner, 'product_purchase', '18.00', '2026-12-05 10:00', pv: '15');
        $program('A', '2026-12-05 10:00', '2027-01-05 10:00');
        $this->sale($partner, 'product_purchase', '70.00', '2026-12-06 10:00');

        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $this->getJson('/api/v1/admin/dashboard?from=2026-12-01&to=2026-12-31&market=KZ')->assertOk()
            ->assertJsonPath('start_activations', ['count' => 1, 'amount' => '30.00'])
            ->assertJsonPath('programs.0.total', '0.00');
        $this->getJson('/api/v1/admin/dashboard?market=UZ')->assertOk()->assertJsonPath('start_activations.count', 0)->assertJsonPath('totals.turnover', '0.00');
    }

    public function test_the_range_covers_whole_office_days(): void
    {
        $partner = User::factory()->create(['market' => 'UZ']);
        foreach (['2026-11-30 23:59' => '1.00', '2026-12-01 00:00' => '2.00', '2026-12-02 23:59' => '4.00', '2026-12-03 00:00' => '8.00'] as $at => $amount) {
            $this->sale($partner, 'product_purchase', $amount, $at);
        }
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $this->getJson('/api/v1/admin/dashboard?from=2026-12-01&to=2026-12-02')->assertOk()->assertJsonPath('totals.turnover', '6.00');
        $this->getJson('/api/v1/admin/dashboard?to=2026-12-02')->assertOk()->assertJsonPath('totals.turnover', '7.00');
        $this->getJson('/api/v1/admin/dashboard?from=2026-12-03&to=2026-12-01')->assertUnprocessable()->assertJsonValidationErrors('to');
    }
}
