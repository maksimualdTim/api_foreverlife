<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ActivityPeriod;
use App\Models\BinaryTreeNode;
use App\Models\BonusPayout;
use App\Models\BonusSettlement;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OutboxEvent;
use App\Models\Package;
use App\Models\PvEvent;
use App\Models\RankReward;
use App\Models\User;
use App\Models\UserProgram;
use App\Models\UserRankHistory;
use App\Services\ActivityPeriodService;
use App\Services\OutboxService;
use App\Services\ProgramService;
use App\Services\ProjectionService;
use App\Services\RankRewardService;
use App\Services\Tree\StatusService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class AdminReportsTest extends TestCase
{
    use LazilyRefreshDatabase;

    private int $legacyId = 0;

    private function legacyOrder(User $user, string $type = 'package_purchase', string $amount = '400.00', string $at = '2025-03-10 12:00', int $package = 3, string $name = 'Pro'): Order
    {
        $time = $this->tashkent($at);
        $order = Order::factory()->create(['user_id' => $user->id, 'type' => $type, 'status' => 'delivered', 'currency' => 'USD', 'exchange_rate' => '1', 'original_total' => $amount,
            'total' => $amount, 'pv' => '0', 'region_id' => null, 'activity_period_id' => null, 'market' => $user->market, 'legacy_market' => $user->market,
            'legacy_id' => ++$this->legacyId, 'created_at' => $time, 'converted_at' => $time]);
        OrderItem::factory()->create(['order_id' => $order->id, 'type' => $type, 'name' => $name, 'line_total' => $amount, 'pv' => '0',
            'snapshot' => ['legacy' => true, 'legacy_package_id' => $package, 'name' => $name, 'program' => null, 'bonus_eligible' => false]]);

        return $order;
    }

    /** Office wall time as UTC: dates are stored without their zone. */
    private function tashkent(string $time): CarbonImmutable
    {
        return CarbonImmutable::parse($time, 'Asia/Tashkent')->utc();
    }

    /** @param 'B'|'C'|null $package Records the PV as a Pro (B) or Elite (C) package purchase. */
    private function pv(User $user, string $amount, ?string $package = null): void
    {
        $period = app(ActivityPeriodService::class)->at();
        $order = Order::factory()->create(['user_id' => $user->id, 'activity_period_id' => $period->id]);
        $item = OrderItem::factory()->create(['order_id' => $order->id, 'pv' => $amount,
            ...($package === null ? [] : ['type' => 'package_purchase', 'snapshot' => ['program' => $package, 'expires_at' => now()->addYear()->toIso8601String()]])]);
        PvEvent::factory()->create(['user_id' => $user->id, 'order_item_id' => $item->id, 'activity_period_id' => $period->id, 'amount' => $amount, 'occurred_at' => now()]);
        if ($package !== null) {
            UserProgram::factory()->create(['user_id' => $user->id, 'program' => $package, 'activated_at' => now(), 'expires_at' => now()->addYear(), 'order_item_id' => $item->id]);
        }
        app(ProgramService::class)->activateStartProgram($user, now(), $amount);
    }

    public function test_reports_are_for_administrators_only(): void
    {
        $this->getJson('/api/v1/admin/reports/statistics')->assertUnauthorized();
        foreach (['partner', 'manager', 'accountant'] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role]))->getJson('/api/v1/admin/reports/statistics')->assertForbidden();
        }
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        foreach (['statistics', 'travelers', 'ranks', 'packages', 'upgrades', 'bonuses/invite', 'bonuses/cashback', 'bonuses/step'] as $report) {
            $this->getJson('/api/v1/admin/reports/'.$report)->assertOk();
        }
    }

    public function test_a_partner_who_bought_in_the_legacy_system_earns_no_invite_bonus_again(): void
    {
        $this->travelTo($this->tashkent('2026-11-14'));
        $sponsor = User::factory()->create();
        $returning = User::factory()->create(['sponsor_id' => $sponsor->id]);
        $newcomer = User::factory()->create(['sponsor_id' => $sponsor->id]);
        $this->legacyOrder($returning);
        $this->pv($sponsor, '25');
        $this->pv($returning, '100', 'B');
        $period = app(ActivityPeriodService::class)->at();
        app(ProjectionService::class)->reconcile($period, [$returning->id]);
        $this->assertDatabaseHas('user_period_activities', ['user_id' => $sponsor->id, 'activity_period_id' => $period->id, 'invite' => '0']);

        $this->pv($newcomer, '50', 'B');
        app(ProjectionService::class)->reconcile($period, [$newcomer->id]);
        $this->assertDatabaseHas('user_period_activities', ['user_id' => $sponsor->id, 'activity_period_id' => $period->id, 'invite' => '4.00']);
    }

    public function test_legacy_package_history_does_not_make_a_partner_active(): void
    {
        $this->travelTo($this->tashkent('2026-11-14'));
        $partner = User::factory()->create();
        $this->legacyOrder($partner, at: '2026-11-10 10:00');
        $period = app(ActivityPeriodService::class)->at();
        app(ProjectionService::class)->reconcile($period, [$partner->id]);
        $this->assertDatabaseHas('user_period_activities', ['user_id' => $partner->id, 'is_active' => false, 'program' => 'A', 'personal_pv' => '0']);
        $this->assertNull($partner->fresh()->first_qualifying_period_id);
        $this->assertDatabaseCount('pv_events', 0);
    }

    public function test_a_rank_up_grants_travel_and_car_bonuses_in_the_background(): void
    {
        $this->travelTo($this->tashkent('2026-11-14 10:00'));
        $partner = User::factory()->create(['current_rank' => 1]);
        User::factory()->count(3)->create(['sponsor_id' => $partner->id, 'current_rank' => 0]);
        BinaryTreeNode::create(['user_id' => $partner->id]);
        DB::table('binary_tree_volumes')->insert(['user_id' => $partner->id, 'left_volume_with_upgrade' => '10500', 'right_volume_with_upgrade' => '10000']);
        $this->legacyOrder($partner, 'package_purchase', '110.00', '2026-10-01 10:00', 1, 'Start');
        $this->legacyOrder($partner, 'package_upgrade', '290.00', '2026-10-20 10:00', 3, 'Pro');

        DB::transaction(fn () => app(StatusService::class)->recalculate([$partner->id]));

        $this->assertSame(2, $partner->fresh()->current_rank);
        $event = OutboxEvent::where('event_key', 'rank-rewards:'.$partner->id.':2')->sole();
        $this->assertEquals(['user_id' => $partner->id, 'from' => 1, 'to' => 2], $event->payload);
        $this->assertDatabaseCount('rank_rewards', 0);
        app(OutboxService::class)->process($event->id);
        $this->assertNotNull($event->fresh()->processed_at);
        // Pro within 30 days of the first package: two Bronze trips.
        $this->assertSame([[2, 1, '500.00'], [2, 2, '500.00']], RankReward::where('user_id', $partner->id)->orderBy('slot')->get()
            ->map(fn (RankReward $reward): array => [$reward->rank, $reward->slot, $reward->amount])->all());
    }

    public function test_rank_rewards_follow_the_legacy_rules_and_are_idempotent(): void
    {
        $service = app(RankRewardService::class);
        $late = User::factory()->create(['current_rank' => 5]);
        UserRankHistory::create(['user_id' => $late->id, 'rank' => 5, 'awarded_at' => '2026-11-01 10:00:00+05']);
        $this->legacyOrder($late, at: '2025-01-01 10:00', package: 1, name: 'Start');
        $this->legacyOrder($late, at: '2025-03-01 10:00');
        // A trip already imported from legacy keeps its slot.
        RankReward::factory()->create(['user_id' => $late->id, 'rank' => 3, 'slot' => 1, 'amount' => '700', 'is_traveled' => true]);

        $this->assertCount(4, $service->grant($late, 1, 5, dryRun: true));
        $this->assertDatabaseCount('rank_rewards', 1);
        $granted = $service->grant($late, 1, 5);
        $this->assertSame([['travel', 2, 1, '500'], ['travel', 4, 1, '1000'], ['travel', 5, 1, '500'], ['auto', 5, 1, '12000']],
            array_map(fn (array $reward): array => [$reward['type'], $reward['rank'], $reward['slot'], $reward['amount']], $granted));
        $this->assertSame('2026-11-01', $granted[0]['awarded_at']->setTimezone('Asia/Tashkent')->toDateString());
        $this->assertSame([], $service->grant($late, 1, 5));

        $this->assertSame([], $service->grant(User::factory()->create(['current_rank' => 4]), 1, 4), 'No rank history, nothing to grant.');
        $this->artisan('ranks:grant-rewards', ['--dry-run' => true])->expectsOutputToContain('Would grant 0 rewards.')->assertSuccessful();
    }

    public function test_statistics_combine_legacy_and_new_data_by_month(): void
    {
        $this->travelTo($this->tashkent('2026-11-20 10:00'));
        $admin = User::factory()->create(['role' => 'admin']);
        $uz = User::factory()->create(['created_at' => $this->tashkent('2026-03-05')]);
        $kz = User::factory()->create(['market' => 'KZ', 'created_at' => $this->tashkent('2026-03-06')]);
        $this->legacyOrder($uz, 'package_purchase', '400.00', '2026-03-10 12:00');
        $this->legacyOrder($kz, 'package_upgrade', '290.00', '2026-03-31 23:30');
        $this->legacyOrder($uz, 'package_purchase', '110.00', '2025-12-31 23:00');
        DB::table('legacy_report_entries')->insert([
            ['market' => 'UZ', 'source' => 'st', 'legacy_id' => 1, 'kind' => 'invite', 'user_id' => $uz->id, 'amount' => '40', 'occurred_at' => $this->tashkent('2026-03-10')],
            ['market' => 'UZ', 'source' => 'summs', 'legacy_id' => 2, 'kind' => 'step', 'user_id' => $uz->id, 'amount' => '13.20', 'occurred_at' => $this->tashkent('2026-03-08')],
            ['market' => 'UZ', 'source' => 'summs', 'legacy_id' => 3, 'kind' => 'card_topup', 'user_id' => $uz->id, 'amount' => '100', 'occurred_at' => $this->tashkent('2026-03-09')],
            ['market' => 'UZ', 'source' => 'service_fee', 'legacy_id' => 4, 'kind' => 'turnover', 'user_id' => null, 'amount' => '80', 'occurred_at' => $this->tashkent('2026-03-10')],
        ]);
        $period = ActivityPeriod::factory()->create(['starts_at' => $this->tashkent('2026-03-08'), 'ends_at' => $this->tashkent('2026-04-08'), 'status' => 'settled']);
        BonusPayout::factory()->create(['activity_period_id' => $period->id, 'user_id' => $uz->id, 'type' => 'binary', 'amount' => '6.80']);
        BonusPayout::factory()->create(['activity_period_id' => $period->id, 'user_id' => $uz->id, 'type' => 'cashback', 'amount' => '7.50']);
        RankReward::factory()->create(['user_id' => $uz->id, 'awarded_at' => $this->tashkent('2026-03-15')]);
        RankReward::factory()->auto()->create(['user_id' => $kz->id, 'awarded_at' => $this->tashkent('2026-03-15')]);

        $march = $this->actingAs($admin)->getJson('/api/v1/admin/reports/statistics?year=2026')->assertOk()
            ->assertJsonPath('year', 2026)->assertJsonPath('years', [2026, 2025])->json('months.2');
        $this->assertSame(['month' => 3, 'users' => 2, 'travels' => '500.00', 'auto' => '12000.00', 'islambek' => '38.50', 'shohida' => '11.55', 'step' => '20.00',
            'invite' => '40.00', 'cashback' => '7.50', 'pool' => '0.00', 'packages' => '400.00', 'upgrades' => '290.00', 'turnover' => '770.00', 'cards' => '100.00'], $march);

        $this->getJson('/api/v1/admin/reports/statistics?year=2026&market=KZ')->assertOk()
            ->assertJsonPath('months.2.users', 1)->assertJsonPath('months.2.turnover', '290.00')->assertJsonPath('months.2.travels', '0.00')
            ->assertJsonPath('totals.auto', '12000.00');
        $this->getJson('/api/v1/admin/reports/statistics?year=2025')->assertOk()->assertJsonPath('months.11.packages', '110.00')->assertJsonPath('totals.packages', '110.00');
        $this->getJson('/api/v1/admin/reports/statistics?year=2019')->assertJsonValidationErrors('year');
    }

    public function test_package_and_upgrade_reports_list_legacy_and_new_orders(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $alice = User::factory()->create(['first_name' => 'Алиса', 'last_name' => 'Каримова']);
        $bob = User::factory()->create(['first_name' => 'Бобур', 'last_name' => 'Ахмедов']);
        $this->legacyOrder($alice, name: 'Pro');
        $this->legacyOrder($bob, amount: '110.00', at: '2025-04-01', package: 1, name: 'Start');
        $this->legacyOrder($bob, 'package_upgrade', '290.00');
        $package = Package::factory()->create(['name' => 'B пакет']);
        $order = Order::factory()->create(['user_id' => $alice->id, 'type' => 'package_purchase', 'total' => '500']);
        OrderItem::factory()->create(['order_id' => $order->id, 'type' => 'package_purchase', 'name' => 'B пакет / База', 'line_total' => '500', 'snapshot' => ['name' => 'B пакет', 'package_id' => $package->id]]);

        $this->actingAs($admin)->getJson('/api/v1/admin/reports/packages')->assertOk()
            ->assertJsonPath('orders.total', 3)->assertJsonPath('total_amount', '1010.00')->assertJsonPath('packages', ['B пакет', 'Pro', 'Start'])
            ->assertJsonPath('orders.data.0.package', 'B пакет')->assertJsonPath('orders.data.0.legacy_id', null)->assertJsonPath('orders.data.0.user.name', 'Алиса Каримова');
        $this->getJson('/api/v1/admin/reports/packages?'.http_build_query(['package' => 'Start', 'q' => 'бобур']).'')->assertOk()->assertJsonPath('orders.total', 1)->assertJsonPath('orders.data.0.amount', '110.00');
        $this->getJson('/api/v1/admin/reports/upgrades')->assertOk()->assertJsonPath('orders.total', 1)->assertJsonPath('orders.data.0.amount', '290.00');
    }

    public function test_bonus_reports_combine_legacy_rows_and_payouts(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $sponsor = User::factory()->create(['first_name' => 'Шохида', 'last_name' => 'Саидова']);
        $referral = User::factory()->create(['first_name' => 'Барно', 'last_name' => 'Ибрагимова']);
        DB::table('legacy_report_entries')->insert(['market' => 'UZ', 'source' => 'st', 'legacy_id' => 9, 'kind' => 'invite', 'user_id' => $sponsor->id, 'counterparty_user_id' => $referral->id,
            'amount' => '40', 'is_paid' => false, 'title' => 'Бонус предоставлен', 'occurred_at' => CarbonImmutable::parse('2025-05-01')]);
        $period = app(ActivityPeriodService::class)->at();
        BonusPayout::factory()->create(['activity_period_id' => $period->id, 'user_id' => $sponsor->id, 'type' => 'invite', 'amount' => '12.00']);
        BonusPayout::factory()->create(['activity_period_id' => $period->id, 'type' => 'cashback', 'amount' => '3.00']);

        $this->actingAs($admin)->getJson('/api/v1/admin/reports/bonuses/invite')->assertOk()
            ->assertJsonPath('bonuses.total', 2)->assertJsonPath('total_amount', '52.00')
            ->assertJsonPath('bonuses.data.0.source', 'payout')->assertJsonPath('bonuses.data.0.is_paid', true)
            ->assertJsonPath('bonuses.data.1.source', 'legacy')->assertJsonPath('bonuses.data.1.counterparty', 'Барно Ибрагимова')
            ->assertJsonPath('bonuses.data.1.is_paid', false)->assertJsonPath('bonuses.data.1.user.name', 'Шохида Саидова');
        $this->getJson('/api/v1/admin/reports/bonuses/invite?'.http_build_query(['q' => 'барно']).'')->assertJsonPath('bonuses.total', 0);
        $this->getJson('/api/v1/admin/reports/bonuses/cashback')->assertJsonPath('bonuses.total', 1)->assertJsonPath('total_amount', '3.00');
        $this->getJson('/api/v1/admin/reports/bonuses/step')->assertJsonPath('bonuses.total', 0);
        $this->getJson('/api/v1/admin/reports/bonuses/binary')->assertNotFound();
    }

    public function test_the_legacy_hamkor_bonus_paid_after_the_import_is_counted_once(): void
    {
        $this->travelTo($this->tashkent('2026-11-20 10:00'));
        $sponsor = User::factory()->create(['last_name' => 'Саидова']);
        DB::table('legacy_report_entries')->insert(['market' => 'UZ', 'source' => 'st', 'legacy_id' => 9, 'kind' => 'invite', 'user_id' => $sponsor->id, 'amount' => '40', 'title' => 'Бонус предоставлен', 'occurred_at' => $this->tashkent('2026-10-30')]);
        $period = ActivityPeriod::factory()->create(['starts_at' => $this->tashkent('2026-11-08'), 'ends_at' => $this->tashkent('2026-12-08')]);
        $run = BonusSettlement::create(['run_at' => $this->tashkent('2026-11-16')->utc(), 'activity_period_id' => $period->id, 'started_at' => now()]);
        BonusPayout::factory()->create(['activity_period_id' => $period->id, 'bonus_settlement_id' => $run->id, 'user_id' => $sponsor->id, 'type' => 'invite', 'amount' => '65.00']);
        $balance = ['user_id' => $sponsor->id, 'market' => 'UZ', 'source' => 'users'];
        DB::table('legacy_hamkor_balances')->insert([[...$balance, 'legacy_id' => 1, 'amount' => '40', 'bonus_settlement_id' => $run->id], [...$balance, 'legacy_id' => 2, 'amount' => '11', 'bonus_settlement_id' => null]]);

        $this->actingAs(User::factory()->create(['role' => 'admin']));
        foreach (['', '?q='.urlencode('Саидова')] as $query) {
            $this->getJson('/api/v1/admin/reports/bonuses/invite'.$query)->assertOk()->assertJsonPath('bonuses.total', 2)->assertJsonPath('total_amount', '65.00');
        }
        $this->getJson('/api/v1/admin/reports/bonuses/invite?q=none')->assertJsonPath('total_amount', '0.00');
        $this->getJson('/api/v1/admin/reports/statistics?year=2026&market=UZ')->assertOk()
            ->assertJsonPath('months.9.invite', '40.00')->assertJsonPath('months.10.invite', '25.00')->assertJsonPath('totals.invite', '65.00');
        $this->getJson('/api/v1/admin/reports/statistics?year=2026&market=KZ')->assertJsonPath('totals.invite', '0.00');
    }

    public function test_ranks_report_lists_current_status_and_award_date(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $gold = User::factory()->create(['current_rank' => 4, 'first_name' => 'Голд']);
        UserRankHistory::create(['user_id' => $gold->id, 'rank' => 4, 'awarded_at' => '2026-05-01 10:00:00+00']);
        User::factory()->create(['current_rank' => 0]);
        User::factory()->create(['current_rank' => -1]);

        $this->actingAs($admin)->getJson('/api/v1/admin/reports/ranks')->assertOk()->assertJsonPath('users.total', 2)
            ->assertJsonPath('users.data.0.rank', 4)->assertJsonPath('users.data.0.awarded_at', '2026-05-01T10:00:00.000000Z');
        $this->getJson('/api/v1/admin/reports/ranks?'.http_build_query(['rank' => 4, 'q' => 'голд']).'')->assertJsonPath('users.total', 1);
        $this->getJson('/api/v1/admin/reports/ranks?rank=3')->assertJsonPath('users.total', 0);
    }

    public function test_travelers_report_filters_trips_and_marks_them(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $traveler = User::factory()->create(['first_name' => 'Путник']);
        $used = RankReward::factory()->create(['user_id' => $traveler->id, 'rank' => 2, 'slot' => 1, 'amount' => '500', 'is_traveled' => true, 'traveled_at' => now()]);
        $open = RankReward::factory()->create(['user_id' => $traveler->id, 'rank' => 2, 'slot' => 2, 'amount' => '500']);
        RankReward::factory()->create(['rank' => 3, 'amount' => '700', 'awarded_at' => CarbonImmutable::parse('2025-01-10')]);
        $car = RankReward::factory()->auto()->create(['user_id' => $traveler->id]);
        $this->legacyOrder($traveler);

        $this->actingAs($admin)->getJson('/api/v1/admin/reports/travelers')->assertOk()
            ->assertJsonPath('travelers.total', 2)->assertJsonPath('total_amount', '1700.00')
            ->assertJsonPath('travelers.data.0.summary', ['trips_total' => 2, 'trips_used' => 1, 'trips_left' => 1, 'amount_total' => '1000.00', 'amount_used' => '500.00', 'amount_left' => '500.00'])
            ->assertJsonCount(1, 'travelers.data.0.orders');
        $this->getJson('/api/v1/admin/reports/travelers?'.http_build_query(['traveled' => 'no', 'q' => 'путник']).'')->assertJsonPath('travelers.total', 1)->assertJsonCount(1, 'travelers.data.0.trips');
        $this->getJson('/api/v1/admin/reports/travelers?status=3&from=2025-01-01&to=2025-01-31')->assertJsonPath('travelers.total', 1)->assertJsonPath('total_amount', '700.00');
        $this->getJson('/api/v1/admin/reports/travelers?trips_count=2')->assertJsonPath('travelers.total', 1);

        $this->patchJson('/api/v1/admin/reports/travelers/'.$open->id, ['traveled' => true])->assertOk()->assertJsonPath('trip.is_traveled', true);
        $this->assertNotNull($open->fresh()->traveled_at);
        $this->patchJson('/api/v1/admin/reports/travelers/'.$used->id, ['traveled' => false])->assertOk();
        $this->assertNull($used->fresh()->traveled_at);
        $this->patchJson('/api/v1/admin/reports/travelers/'.$car->id, ['traveled' => true])->assertNotFound();
    }
}
