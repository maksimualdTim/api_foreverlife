<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\PartnerRank;
use App\Models\BonusPayout;
use App\Models\User;
use App\Models\UserPeriodActivity;
use App\Services\ActivityPeriodService;
use App\Services\BonusSettlementService;
use App\Services\OfficeMaintenanceService;
use App\Services\PoolBonusCalculator;
use App\Services\ProjectionService;
use App\Services\Reports\PoolBonusReport;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Support\CommerceFixtures;
use Tests\TestCase;

final class PoolBonusTest extends TestCase
{
    use CommerceFixtures;
    use LazilyRefreshDatabase;

    /** @var array<string, User> */
    private array $users = [];

    /**
     * Gold partner: branch A (inactive A with an active 1300 PV partner), B (1250), C (700 + 500) and D (100).
     * Silver partner: three 700 PV branches. Platinum partner: three 800 PV branches. Inactive gold partner: three 1500 PV branches.
     * Company PV: 12 925.
     */
    private function network(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-14 12:00', 'Asia/Tashkent'));
        $partner = fn (string $name, ?User $sponsor = null, int $rank = -1): User => $this->users[$name] = User::factory()->create(['sponsor_id' => $sponsor?->id, 'current_rank' => $rank, 'first_name' => $name]);
        $gold = $partner('gold', rank: PartnerRank::Gold->value);
        $this->pv($gold, '25');
        $a = $partner('a', $gold);
        $this->pv($partner('a1', $a), '1300');
        $this->pv($partner('b', $gold), '1250');
        $c = $partner('c', $gold);
        $this->pv($c, '700');
        $this->pv($partner('c1', $c), '500');
        $this->pv($partner('d', $gold), '100');
        $silver = $partner('silver', rank: PartnerRank::Silver->value);
        $this->pv($silver, '25');
        $platinum = $partner('platinum', rank: PartnerRank::Platinum->value);
        $this->pv($platinum, '25');
        $sleeping = $partner('sleeping', rank: PartnerRank::Gold->value);
        foreach (range(1, 3) as $branch) {
            $this->pv($partner('s'.$branch, $silver), '700');
            $this->pv($partner('p'.$branch, $platinum), '800');
            $this->pv($partner('z'.$branch, $sleeping), '1500');
        }
    }

    public function test_the_eighth_pays_equal_pool_shares_to_partners_whose_three_largest_branches_reach_each_tier(): void
    {
        $this->network();
        $this->travelTo(CarbonImmutable::parse('2026-12-08 00:00', 'Asia/Tashkent'));
        config(['services.telegram.bot_token' => 'test', 'services.telegram.transfers_chat_id' => '-123']);
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/bottest/sendMessage' => Http::response(['ok' => true]), 'https://api.telegram.org/bottest/sendDocument' => Http::response(['ok' => true])]);

        $run = app(BonusSettlementService::class)->settle(CarbonImmutable::parse('2026-12-08', 'Asia/Tashkent'));
        app(BonusSettlementService::class)->settle(CarbonImmutable::parse('2026-12-08', 'Asia/Tashkent'));

        // Silver pool: 2% of 12 925 = 258.50 for gold, silver and platinum; gold pool: 1% = 129.25 for gold alone.
        $this->assertSame('215.41', $this->users['gold']->fresh()->balance);
        $this->assertSame('86.16', $this->users['silver']->fresh()->balance);
        $this->assertSame('86.16', $this->users['platinum']->fresh()->balance);
        $this->assertSame('0.00', $this->users['sleeping']->fresh()->balance);
        $this->assertSame('387.73', $run->totals['pool']);
        $this->assertSame(3, BonusPayout::where('type', 'pool')->count());
        $this->assertDatabaseCount('pool_bonus_funds', 12);
        $this->assertDatabaseHas('pool_bonus_funds', ['bonus_settlement_id' => $run->id, 'market' => 'UZ', 'rank' => 3, 'company_pv' => '12925.00', 'fund' => '258.50', 'participants' => 3, 'share' => '86.16']);
        $this->assertDatabaseHas('pool_bonus_funds', ['bonus_settlement_id' => $run->id, 'market' => 'UZ', 'rank' => 4, 'fund' => '129.25', 'participants' => 1, 'share' => '129.25']);
        $this->assertDatabaseHas('pool_bonus_funds', ['bonus_settlement_id' => $run->id, 'market' => 'UZ', 'rank' => 5, 'fund' => '129.25', 'participants' => 0, 'share' => '0.00']);
        $this->assertDatabaseHas('pool_bonus_funds', ['bonus_settlement_id' => $run->id, 'market' => 'KZ', 'rank' => 3, 'company_pv' => '0.00', 'fund' => '0.00', 'participants' => 0]);
        $this->assertDatabaseHas('notifications', ['user_id' => $this->users['gold']->id, 'type' => 'pool_bonus_credited', 'message' => 'Pool-бонус: 215.41 у.е.']);
        $lines = BonusPayout::where('type', 'pool')->where('user_id', $this->users['gold']->id)->value('calculation')['lines'];
        $this->assertSame([3, 4], array_column($lines, 'tier'));
        $this->assertSame(['1300.00', '1250.00', '1200.00'], array_column($lines[0]['branches'], 'pv'));
        $this->assertSame($this->users['a']->public_id, $lines[0]['branches'][0]['public_id']);

        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/sendMessage') && str_contains($request['text'], '• Pool (сумма): 387.73 у.е.'));
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/sendMessage') && str_contains($request['text'], 'Pool-бонус за 08.11.2026 – 07.12.2026')
            && str_contains($request['text'], 'Узбекистан — товарооборот: 12 925.00 PV') && str_contains($request['text'], 'Казахстан — товарооборот: 0.00 PV') && str_contains($request['text'], 'Серебро (3 ветки от 700.00 PV, 2%): фонд 258.50 у.е., участников 3, по 86.16 у.е.')
            && str_contains($request['text'], 'Выплачено: 387.73 у.е. | Получателей: 3'));
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/sendDocument') && $request->isMultipart());
        Http::assertSentCount(4);

        app(OfficeMaintenanceService::class)->disable();
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->getJson('/api/v1/admin/reports/pool-bonuses')->assertOk()
            ->assertJsonPath('total_paid', '387.73')->assertJsonPath('runs.0.paid', '387.73')->assertJsonPath('runs.0.recipients', 3)
            ->assertJsonPath('runs.0.markets.0.market', 'UZ')->assertJsonPath('runs.0.markets.0.company_pv', '12925.00')->assertJsonPath('runs.0.markets.0.tiers.0.code', 'silver')
            ->assertJsonPath('runs.0.markets.0.tiers.0.participants', 3)->assertJsonPath('runs.0.markets.1.market', 'KZ')->assertJsonCount(6, 'runs.0.markets.1.tiers')
            ->assertJsonPath('current.markets.0.company_pv', '0.00')->assertJsonCount(2, 'current.markets')->assertJsonCount(6, 'current.markets.0.tiers');
        $this->getJson('/api/v1/admin/reports/bonuses/pool')->assertOk()->assertJsonPath('bonuses.total', 3)->assertJsonPath('total_amount', '387.73');

        $report = app(PoolBonusReport::class);
        $path = tempnam(sys_get_temp_dir(), 'pool-test-');
        $report->writeWorkbook($report->funds($run), $report->payouts($run), $path);
        $book = IOFactory::load($path);
        unlink($path);
        $payouts = $book->getSheetByName('Выплаты')->toArray(null, false, false);
        $this->assertSame([$this->users['gold']->public_id, 'Золото', 'Серебро, Золото', $this->users['a']->public_id, 1300, 215.41],
            [$payouts[1][1], $payouts[1][3], $payouts[1][4], $payouts[1][5], (int) $payouts[1][6], (float) $payouts[1][11]]);
        $this->assertSame(['Итого', 387.73], [$payouts[4][0], (float) $payouts[4][11]]);
        $this->assertSame(['Серебро', 258.5, 3, 86.16], array_map(fn ($value) => is_numeric($value) ? $value + 0 : $value, array_values(array_intersect_key($book->getSheetByName('Фонды')->toArray(null, false, false)[1], array_flip([0, 4, 5, 6])))));
    }

    /** @return array<string, string> the expected income of the network's partners in the admin list, the highest first */
    private function expectedIncome(): array
    {
        $rows = $this->actingAs(User::factory()->create(['role' => 'admin', 'first_name' => 'admin']))->getJson('/api/v1/admin/users?sort=expected_income&direction=desc')->assertOk()->json('users.data');

        return array_intersect_key(array_column($rows, 'expectedIncome', 'firstName'), array_flip(['gold', 'silver', 'platinum', 'sleeping']));
    }

    public function test_the_expected_income_includes_the_pool_bonus_and_follows_purchases_of_the_whole_network(): void
    {
        $this->network();
        $this->artisan('bonuses:recalculate')->assertSuccessful();

        // The cashback of their own 25 PV is 7.50; the pool shares are those the accrual on the 8th would pay now.
        $this->actingAs($this->users['gold'])->getJson('/api/v1/dashboard')->assertOk()
            ->assertJsonPath('payouts.bonuses', ['cashback' => '7.50', 'invite' => '0.00', 'binary' => '0.00', 'pool' => '215.41', 'source' => 'projection'])
            ->assertJsonPath('payouts.total', '222.91');
        $this->assertSame(['gold' => '222.91', 'platinum' => '93.66', 'silver' => '93.66', 'sleeping' => '0'], $this->expectedIncome());

        // A purchase outside of the participants' teams changes their shares at the next refresh: 2% and 1% of 13 925.
        $outsider = User::factory()->create();
        $this->pv($outsider, '1000');
        app(ProjectionService::class)->reconcile(app(ActivityPeriodService::class)->at(), [$outsider->id, $this->users['gold']->id]);
        $this->assertSame('222.91', $this->users['gold']->fresh()->expected_income);
        $this->users['platinum']->forceFill(['banned_at' => now()])->save();
        // A participant may have no activity row in the period yet.
        UserPeriodActivity::where('user_id', $this->users['silver']->id)->delete();
        $this->artisan('bonuses:refresh-pool')->assertSuccessful();
        $this->artisan('bonuses:refresh-pool')->assertSuccessful();

        $this->assertSame(['gold' => '286.00', 'silver' => '146.75', 'sleeping' => '0', 'platinum' => '0'], $this->expectedIncome());
        $this->assertSame('7.50', $this->users['platinum']->fresh()->expected_income);
    }

    public function test_a_closed_period_shows_the_paid_pool_bonus_and_the_new_one_starts_without_it(): void
    {
        $this->network();
        $this->artisan('bonuses:recalculate')->assertSuccessful();
        $closed = app(ActivityPeriodService::class)->at();
        // The last purchase before the accrual is not in the forecast yet.
        $this->pv(User::factory()->create(), '1000');
        config(['services.telegram.bot_token' => 'test', 'services.telegram.transfers_chat_id' => '-123']);
        Http::fake(['https://api.telegram.org/bottest/*' => Http::response(['ok' => true])]);
        $this->travelTo(CarbonImmutable::parse('2026-12-08 00:00', 'Asia/Tashkent'));
        app(BonusSettlementService::class)->settle(CarbonImmutable::parse('2026-12-08', 'Asia/Tashkent'));
        app(OfficeMaintenanceService::class)->disable();
        $gold = $this->users['gold'];

        $this->assertDatabaseHas('user_period_activities', ['user_id' => $gold->id, 'activity_period_id' => $closed->id, 'pool' => '232.08']);
        $this->actingAs($gold)->getJson('/api/v1/dashboard?period='.$closed->id)->assertOk()
            ->assertJsonPath('payouts.bonuses.pool', '232.08')->assertJsonPath('payouts.bonuses.source', 'payouts');

        $this->artisan('bonuses:refresh-pool')->assertSuccessful();
        $this->assertSame('0.00', $gold->fresh()->expected_income);
        $this->assertDatabaseHas('user_period_activities', ['user_id' => $gold->id, 'activity_period_id' => $closed->id, 'pool' => '232.08']);
        $this->getJson('/api/v1/dashboard')->assertOk()->assertJsonPath('payouts.bonuses.pool', '0.00')->assertJsonPath('payouts.total', '0.00');
    }

    public function test_linear_tree_shows_team_pv_by_branch_loads_levels_on_demand_and_reports_pool_progress(): void
    {
        $this->network();
        app(ProjectionService::class)->reconcile(app(ActivityPeriodService::class)->at());
        $gold = $this->users['gold'];

        $response = $this->actingAs($gold)->getJson('/api/v1/tree/linear?depth=1')->assertOk()
            ->assertJsonPath('tree.publicId', $gold->public_id)->assertJsonPath('tree.teamPv', '3875.00')->assertJsonPath('tree.partnersCount', 4)
            ->assertJsonPath('tree.children.0.publicId', $this->users['a']->public_id)->assertJsonPath('tree.children.0.isActive', false)
            ->assertJsonPath('tree.children.0.teamPv', '1300.00')->assertJsonPath('tree.children.0.isExpanded', false)->assertJsonPath('tree.children.0.children', [])
            ->assertJsonPath('tree.children.2.teamPv', '1200.00')->assertJsonPath('tree.children.2.personalPv', '700.00')->assertJsonPath('tree.children.3.isExpanded', true)
            ->assertJsonPath('pool.largestBranches', ['1300.00', '1250.00', '1200.00'])->assertJsonPath('pool.status.code', 'gold');
        $tiers = collect($response->json('pool.tiers'))->keyBy('code');
        $this->assertTrue($tiers['silver']['qualified']);
        $this->assertTrue($tiers['gold']['qualified']);
        $this->assertFalse($tiers['platinum']['qualified']);
        $this->assertFalse($tiers['platinum']['statusReached']);
        $this->assertSame(0, $tiers['platinum']['branchesReached']);

        $this->getJson('/api/v1/tree/linear')->assertOk()->assertJsonPath('tree.children.0.isExpanded', true)
            ->assertJsonPath('tree.children.0.children.0.publicId', $this->users['a1']->public_id)->assertJsonPath('tree.children.0.children.0.level', 2);
        $this->getJson('/api/v1/tree/linear?depth=1&public_id='.$this->users['a']->public_id)->assertOk()
            ->assertJsonPath('tree.level', 0)->assertJsonPath('tree.children.0.publicId', $this->users['a1']->public_id);
        $this->getJson('/api/v1/tree/linear?public_id='.$this->users['silver']->public_id)->assertNotFound();
        $this->getJson('/api/v1/tree/linear?depth=9')->assertJsonValidationErrors('depth');
    }

    public function test_a_partner_joins_every_tier_up_to_their_status_that_their_third_branch_reaches(): void
    {
        $calculator = app(PoolBonusCalculator::class);

        $this->assertSame([3, 4, 5, 6, 7], $calculator->qualifiedTiers(PartnerRank::Brilliant, ['30000', '40000', '50000', '10']));
        $this->assertSame([3, 4, 5, 6, 7, 9], $calculator->qualifiedTiers(PartnerRank::Prime, ['30000', '40000', '50000']));
        $this->assertSame([3], $calculator->qualifiedTiers(PartnerRank::Ruby, ['5000', '5000', '1199.99']));
        $this->assertSame([], $calculator->qualifiedTiers(PartnerRank::Prime, ['90000', '90000']));
        $this->assertSame([], $calculator->qualifiedTiers(PartnerRank::Bronze, ['900', '900', '900']));
    }
}
