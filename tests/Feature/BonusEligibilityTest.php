<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\PartnerRank;
use App\Models\BinaryTreeNode;
use App\Models\BonusAccrual;
use App\Models\BonusPayout;
use App\Models\BonusSettlement;
use App\Models\User;
use App\Models\UserProgram;
use App\Models\VolumeContribution;
use App\Services\ActivityPeriodService;
use App\Services\BonusSettlementService;
use App\Services\OfficeMaintenanceService;
use App\Services\ProjectionService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\CommerceFixtures;
use Tests\TestCase;

/** Who receives the scheduled bonuses (only partners active on the accrual date and not banned) and how much one accrual pays at most. */
final class BonusEligibilityTest extends TestCase
{
    use CommerceFixtures;
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.telegram.bot_token' => 'test', 'services.telegram.transfers_chat_id' => '-123']);
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/bottest/*' => Http::response(['ok' => true])]);
        $this->travelTo($this->tashkent('2026-10-14 12:00'));
    }

    private function tashkent(string $time): CarbonImmutable
    {
        return CarbonImmutable::parse($time, 'Asia/Tashkent');
    }

    private function settle(string $date): BonusSettlement
    {
        $this->travelTo($this->tashkent($date));

        return app(BonusSettlementService::class)->settle($this->tashkent($date));
    }

    /** @param 'A'|'B'|'C' $program */
    private function activate(User $user, string $program, string $expiresAt): void
    {
        UserProgram::factory()->create(['user_id' => $user->id, 'program' => $program, 'activated_at' => now(), 'expires_at' => $this->tashkent($expiresAt)->utc()]);
    }

    /** @return array{0: User, 1: User, 2: User} the root and an active partner in each of its legs */
    private function tree(): array
    {
        [$root, $left, $right] = User::factory()->count(3)->create()->all();
        BinaryTreeNode::create(['user_id' => $root->id]);
        BinaryTreeNode::create(['user_id' => $left->id, 'parent_user_id' => $root->id, 'position' => 'left']);
        BinaryTreeNode::create(['user_id' => $right->id, 'parent_user_id' => $root->id, 'position' => 'right']);
        $this->activate($left, 'B', '2027-10-14');
        $this->activate($right, 'B', '2027-10-14');

        return [$root, $left, $right];
    }

    private function stepVolumes(User $user, string $left, string $right, string $paid): void
    {
        $this->assertDatabaseHas('binary_tree_volumes', ['user_id' => $user->id, 'step_left_volume' => $left, 'step_right_volume' => $right, 'step_paid_volume' => $paid]);
    }

    public function test_an_imported_partner_is_paid_only_for_volume_above_what_the_legacy_system_paid(): void
    {
        [$root, $left] = $this->tree();
        $this->activate($root, 'B', '2027-10-14');
        DB::table('binary_tree_volumes')->insert(['user_id' => $root->id, 'step_left_volume' => '1000', 'step_right_volume' => '2000', 'step_paid_volume' => '800']);

        $this->settle('2026-10-16');
        $this->assertSame('24.00', $root->fresh()->balance);
        $this->stepVolumes($root, '1000', '2000', '1000');

        $this->travel(1)->hours();
        // An upgrade counts for the step bonus like any other purchase.
        $this->pv($left, '900', upgrade: true);
        $this->settle('2026-10-24');

        $this->assertSame('132.00', $root->fresh()->balance);
        $this->stepVolumes($root, '1900', '2000', '1900');
    }

    public function test_the_step_volume_of_a_partner_inactive_on_the_accrual_date_burns(): void
    {
        [$root, $left, $right] = $this->tree();
        $this->activate($root, 'C', '2026-10-15');
        $this->pv($left, '1000');
        $this->pv($right, '1500');

        $run = $this->settle('2026-10-16');
        app(BonusSettlementService::class)->settle($this->tashkent('2026-10-16'));

        $this->assertSame('0.00', $root->fresh()->balance);
        $this->assertDatabaseHas('step_volume_burns', ['bonus_settlement_id' => $run->id, 'user_id' => $root->id, 'left_volume' => '1000', 'right_volume' => '1500', 'paid_volume' => '0', 'burned_volume' => '1000']);
        $this->assertDatabaseCount('step_volume_burns', 1);
        // The stronger leg keeps what it had above the match.
        $this->stepVolumes($root, '1000', '1500', '1000');

        $this->travel(1)->hours();
        $this->activate($root, 'B', '2027-10-16');
        $this->pv($left, '200');
        $this->settle('2026-10-24');
        $this->assertSame('24.00', $root->fresh()->balance);
    }

    public function test_a_partner_who_renews_before_the_accrual_date_keeps_the_volume(): void
    {
        [$root, $left, $right] = $this->tree();
        $this->activate($root, 'C', '2026-10-15');
        $this->pv($left, '100');
        $this->pv($right, '100');
        $this->travelTo($this->tashkent('2026-10-15 18:00'));
        $this->pv($root, '25');

        $this->settle('2026-10-16');

        // Paid at the rate of the program running on the accrual date, Start.
        $this->assertSame('8.00', $root->fresh()->balance);
        $this->assertDatabaseCount('step_volume_burns', 0);
    }

    public function test_purchases_of_an_inactive_partner_give_step_volume_only_once_they_become_active(): void
    {
        [$root] = $this->tree();
        $this->activate($root, 'B', '2027-10-14');
        $buyer = User::factory()->create();
        BinaryTreeNode::create(['user_id' => $buyer->id, 'parent_user_id' => User::where('id', '>', $root->id)->orderBy('id')->value('id'), 'position' => 'left']);

        $this->pv($buyer, '20');
        $this->assertDatabaseCount('step_volume_credits', 0);

        $this->travel(1)->days();
        $this->pv($buyer, '5');
        $this->stepVolumes($root, '25', '0', '0');
        $this->travel(1)->hours();
        $this->pv($buyer, '10');
        $this->stepVolumes($root, '35', '0', '0');

        // The program has expired: purchases wait again and are not mixed up with the earlier ones.
        $this->travelTo($this->tashkent('2026-11-20 12:00'));
        $this->pv($buyer, '24');
        $this->stepVolumes($root, '35', '0', '0');
        $this->travel(1)->days();
        $this->pv($buyer, '250', package: 'B');
        $this->stepVolumes($root, '309', '0', '0');
    }

    public function test_recalculation_takes_back_volume_given_to_a_partner_who_was_inactive(): void
    {
        [$root, $left] = $this->tree();
        DB::table('binary_tree_volumes')->insert(['user_id' => $root->id, 'left_volume_with_upgrade' => '1020', 'left_volume_without_upgrade' => '1020', 'step_left_volume' => '1020']);
        $period = app(ActivityPeriodService::class)->at();
        $this->pv($left, '500');
        // What the earlier rule recorded: rank volume regardless of activity.
        VolumeContribution::create(['activity_period_id' => $period->id, 'purchaser_id' => $left->id, 'ancestor_id' => $root->id, 'side' => 'left', 'with_upgrade' => '500', 'without_upgrade' => '500']);
        DB::table('binary_tree_volumes')->where('user_id', $root->id)->update(['left_volume_with_upgrade' => '1520', 'left_volume_without_upgrade' => '1520']);

        $this->artisan('bonuses:recalculate')->assertSuccessful();
        $this->artisan('bonuses:recalculate')->assertSuccessful();
        $this->activate($root, 'B', '2027-10-14');
        $this->artisan('bonuses:recalculate')->assertSuccessful();

        $this->assertDatabaseHas('binary_tree_volumes', ['user_id' => $root->id, 'left_volume_with_upgrade' => '1020', 'left_volume_without_upgrade' => '1020', 'step_left_volume' => '1020']);
        $this->assertDatabaseHas('user_period_activities', ['user_id' => $root->id, 'is_active' => true, 'left_pv' => '0']);
    }

    public function test_placement_leaves_out_purchases_of_partners_who_are_still_inactive(): void
    {
        $sponsor = User::factory()->create();
        BinaryTreeNode::create(['user_id' => $sponsor->id]);
        $this->activate($sponsor, 'B', '2027-10-14');
        $partner = User::factory()->create(['sponsor_id' => $sponsor->id]);
        $this->pv($partner, '20');

        $this->actingAs($sponsor)->postJson('/api/v1/tree/placements', ['partner_public_id' => $partner->public_id, 'parent_public_id' => $sponsor->public_id, 'side' => 'left'])->assertOk();
        $this->assertDatabaseCount('step_volume_credits', 0);

        $this->travel(1)->hours();
        $this->pv($partner, '5');
        $this->stepVolumes($sponsor, '25', '0', '0');
    }

    public function test_a_banned_partner_receives_nothing_and_the_step_and_hamkor_bonuses_wait_for_the_unban(): void
    {
        [$root, $left, $right] = $this->tree();
        $this->activate($root, 'B', '2027-10-14');
        $referral = User::factory()->create(['sponsor_id' => $root->id]);
        $this->pv($referral, '250', package: 'B');
        $this->pv($left, '100');
        $this->pv($right, '100');
        $this->pv($root, '100');
        $root->forceFill(['banned_at' => now()])->save();

        $this->settle('2026-10-16');
        $this->settle('2026-11-08');

        $this->assertSame(['0.00', '0.00'], [$root->fresh()->balance, $root->fresh()->gift_balance]);
        $this->assertDatabaseMissing('bonus_payouts', ['user_id' => $root->id]);
        $this->assertDatabaseCount('step_volume_burns', 0);

        $root->forceFill(['banned_at' => null])->save();
        $this->settle('2026-11-16');
        // Step 12% of 100 and Hamkor 10% of 250; the cashback of the closed period is not paid later.
        $this->assertSame(['37.00', '0.00'], [$root->fresh()->balance, $root->fresh()->gift_balance]);
    }

    public function test_the_hamkor_bonus_is_lost_when_the_sponsor_is_inactive_on_the_next_accrual_date(): void
    {
        $sponsor = User::factory()->create();
        $referral = User::factory()->create(['sponsor_id' => $sponsor->id]);
        $this->activate($sponsor, 'B', '2026-10-15');
        $this->pv($referral, '250', package: 'B');

        $this->settle('2026-10-16');
        $this->travel(1)->hours();
        $this->activate($sponsor, 'B', '2027-10-16');
        $this->settle('2026-10-24');

        $this->assertSame('0.00', $sponsor->fresh()->balance);
        $this->assertSame(0, BonusPayout::where('type', 'invite')->count());
    }

    private function legacyHamkor(User $user, string $amount, int $legacyId, string $source = 'users'): void
    {
        DB::table('legacy_hamkor_balances')->insert(['user_id' => $user->id, 'market' => $user->market, 'source' => $source, 'legacy_id' => $legacyId, 'amount' => $amount]);
    }

    public function test_the_unpaid_legacy_hamkor_bonus_is_paid_once_by_the_first_accrual_even_to_an_inactive_partner(): void
    {
        [$active, $inactive] = User::factory()->count(2)->create()->all();
        $this->activate($active, 'B', '2027-10-14');
        $this->pv(User::factory()->create(['sponsor_id' => $active->id]), '250', package: 'B');
        $this->legacyHamkor($active, '51', 1);
        $this->legacyHamkor($active, '11', 1, 'st');
        $this->legacyHamkor($inactive, '40', 2);

        $run = $this->settle('2026-10-16');
        app(BonusSettlementService::class)->settle($this->tashkent('2026-10-16'));
        $this->settle('2026-10-24');

        // 51 and 11 from the legacy system with the new bonus of 10% of 250 in a single payout.
        $this->assertSame(['87.00', '40.00'], [$active->fresh()->balance, $inactive->fresh()->balance]);
        $this->assertSame('87.00', BonusPayout::where('user_id', $active->id)->where('type', 'invite')->sole()->amount);
        $this->assertSame('127.00', $run->totals['invite']);
        $this->assertSame(3, DB::table('legacy_hamkor_balances')->where('bonus_settlement_id', $run->id)->count());
        $this->assertDatabaseHas('notifications', ['user_id' => $inactive->id, 'message' => 'Hamkor бонус: 40.00 у.е.']);
    }

    public function test_the_unpaid_legacy_hamkor_bonus_of_a_banned_partner_waits_for_the_unban(): void
    {
        $partner = User::factory()->create(['banned_at' => now()]);
        $this->legacyHamkor($partner, '40', 1);

        $this->settle('2026-10-16');
        $this->assertSame('0.00', $partner->fresh()->balance);

        $partner->forceFill(['banned_at' => null])->save();
        $this->settle('2026-10-24');
        $this->assertSame('40.00', $partner->fresh()->balance);
    }

    public function test_the_unpaid_legacy_hamkor_bonus_is_expected_income_until_it_is_paid(): void
    {
        [$active, $inactive] = User::factory()->count(2)->create()->all();
        $this->activate($active, 'B', '2027-10-14');
        $this->pv($active, '25');
        $this->legacyHamkor($active, '40', 1);
        $this->legacyHamkor($inactive, '11', 2);
        $reconcile = fn () => app(ProjectionService::class)->reconcile(app(ActivityPeriodService::class)->at(), [$active->id, $inactive->id]);
        $expected = function (): array {
            $rows = collect($this->actingAs(User::factory()->create(['role' => 'admin']))->getJson('/api/v1/admin/users')->assertOk()->json('users.data'))->pluck('expectedIncome', 'id');

            return $rows->map(fn (string $amount): float => (float) $amount)->all();
        };
        $reconcile();

        $this->actingAs($active)->getJson('/api/v1/dashboard')->assertOk()->assertJsonPath('payouts.bonuses.invite', '40.00');
        $this->actingAs($inactive)->getJson('/api/v1/dashboard')->assertOk()->assertJsonPath('payouts.bonuses', ['cashback' => '0.00', 'invite' => '11.00', 'binary' => '0.00', 'pool' => '0.00', 'source' => 'projection']);
        $this->assertSame([47.5, 11.0], [$expected()[$active->public_id], $expected()[$inactive->public_id]]);

        $this->settle('2026-10-16');
        $this->travel(1)->hours();
        $reconcile();
        $this->assertSame([7.5, 0.0], [$expected()[$active->public_id], $expected()[$inactive->public_id]]);
    }

    /** Leaves the partner this much matched step volume to be paid by the next accrual. */
    private function matchedVolume(User $user, string $volume): void
    {
        BinaryTreeNode::create(['user_id' => $user->id]);
        DB::table('binary_tree_volumes')->insert(['user_id' => $user->id, 'step_left_volume' => $volume, 'step_right_volume' => $volume]);
    }

    /** @param 'A'|'B'|'C' $program */
    #[TestWith(['A', '7500', '600.00', '0.00'], 'Start, exactly the limit')]
    #[TestWith(['A', '100000', '600.00', '7400.00'], 'Start')]
    #[TestWith(['B', '100000', '4000.00', '8000.00'], 'Pro')]
    #[TestWith(['C', '100000', '4000.00', '8000.00'], 'Elite')]
    public function test_one_accrual_pays_no_more_than_the_limit_of_the_package_and_the_rest_burns(string $program, string $volume, string $paid, string $overLimit): void
    {
        $partner = User::factory()->create();
        $this->activate($partner, $program, '2027-10-14');
        $this->matchedVolume($partner, $volume);

        $run = $this->settle('2026-10-16');
        $this->settle('2026-10-24');

        $this->assertSame($paid, $partner->fresh()->balance);
        $this->assertSame($paid, $run->totals['binary']);
        $this->assertDatabaseHas('bonus_accruals', ['bonus_settlement_id' => $run->id, 'user_id' => $partner->id, 'type' => 'binary', 'over_limit_amount' => $overLimit]);
        $this->stepVolumes($partner, $volume, $volume, $volume);
    }

    public function test_the_step_and_hamkor_bonuses_share_the_limit_of_each_accrual_and_the_step_bonus_goes_first(): void
    {
        $partner = User::factory()->create();
        $this->activate($partner, 'A', '2027-10-14');
        $this->matchedVolume($partner, '6250');
        $this->pv(User::factory()->create(['sponsor_id' => $partner->id]), '1000', package: 'B');
        $this->legacyHamkor($partner, '50', 1);

        $run = $this->settle('2026-10-16');

        // Step 8% of 6250 is 500. Of the Hamkor bonus, 8% of 1000 and 50 from the legacy system, 100 is left.
        $this->assertSame('600.00', $partner->fresh()->balance);
        $this->assertSame(['500.00', '100.00'], [$run->totals['binary'], $run->totals['invite']]);
        $this->assertSame(['0.00', '0.00', '30.00'], BonusAccrual::orderBy('id')->pluck('over_limit_amount')->all());
        $this->assertDatabaseHas('notifications', ['user_id' => $partner->id, 'message' => 'Hamkor бонус: 100.00 у.е.']);

        // The next accrual has its own limit and does not pay what was over the previous one.
        $this->travel(1)->hours();
        $this->pv(User::factory()->create(['sponsor_id' => $partner->id]), '250', package: 'B');
        $this->settle('2026-10-24');
        $this->assertSame('620.00', $partner->fresh()->balance);
    }

    public function test_a_hamkor_bonus_wholly_over_the_limit_is_not_paid_later_and_the_cashback_has_no_limit(): void
    {
        $partner = User::factory()->create();
        $this->activate($partner, 'A', '2027-10-14');
        $this->pv($partner, '100');
        $this->pv(User::factory()->create(['sponsor_id' => $partner->id]), '250', package: 'B');
        $this->travelTo($this->tashkent('2026-11-01 12:00'));
        $this->matchedVolume($partner, '10000');
        $this->pv(User::factory()->create(['sponsor_id' => $partner->id]), '250', package: 'B');

        $run = $this->settle('2026-11-08');
        $this->settle('2026-11-16');

        $this->assertSame(['600.00', '30.00'], [$partner->fresh()->balance, $partner->fresh()->gift_balance]);
        $this->assertSame(['600.00', '0.00'], [$run->totals['binary'], $run->totals['invite']]);
        $this->assertSame(0, BonusPayout::where('type', 'invite')->count());
        $this->assertSame(['20.00', '20.00'], BonusAccrual::where('type', 'invite')->pluck('over_limit_amount')->all());
    }

    public function test_the_hamkor_bonus_paid_after_an_unban_is_limited_by_the_package_it_was_earned_with(): void
    {
        $sponsor = User::factory()->create();
        $this->activate($sponsor, 'A', '2026-10-20');
        $this->pv(User::factory()->create(['sponsor_id' => $sponsor->id]), '10000', package: 'B');
        $sponsor->forceFill(['banned_at' => now()])->save();
        $this->settle('2026-10-16');
        $sponsor->forceFill(['banned_at' => null])->save();

        $this->settle('2026-10-24');

        $this->assertSame('600.00', $sponsor->fresh()->balance);
    }

    public function test_the_expected_income_is_shown_within_the_payout_limit(): void
    {
        $partner = User::factory()->create();
        $this->activate($partner, 'A', '2027-10-14');
        $this->matchedVolume($partner, '6250');
        $this->pv($partner, '100');
        $this->legacyHamkor($partner, '150', 1);

        app(ProjectionService::class)->reconcile(app(ActivityPeriodService::class)->at(), [$partner->id]);

        $this->actingAs($partner)->getJson('/api/v1/dashboard')->assertOk()
            ->assertJsonPath('payouts.bonuses', ['cashback' => '30.00', 'invite' => '100.00', 'binary' => '500.00', 'pool' => '0.00', 'source' => 'projection']);
        $this->assertSame('630.00', $partner->fresh()->expected_income);
    }

    public function test_an_accrual_takes_what_it_paid_or_burned_out_of_the_expected_income(): void
    {
        [$partner, $expiring] = User::factory()->count(2)->create()->all();
        $this->activate($partner, 'B', '2027-10-14');
        $this->activate($expiring, 'B', '2026-10-15');
        $this->matchedVolume($partner, '1000');
        $this->matchedVolume($expiring, '1000');
        $this->pv($partner, '100');
        $referral = User::factory()->create(['sponsor_id' => $partner->id]);
        $this->pv($referral, '250', package: 'B');
        app(ProjectionService::class)->reconcile(app(ActivityPeriodService::class)->at(), [$partner->id, $expiring->id, $referral->id]);
        // Step 12% of 1000, Hamkor 10% of 250 and the cashback of the partner's own 100 PV.
        $this->assertSame(['175.00', '120.00'], [$partner->fresh()->expected_income, $expiring->fresh()->expected_income]);

        $this->settle('2026-10-16');

        // The cashback is still to be paid on the 8th.
        $this->assertSame(['145.00', '30.00'], [$partner->fresh()->balance, $partner->fresh()->expected_income]);
        $this->assertSame(['0.00', '0.00'], [$expiring->fresh()->balance, $expiring->fresh()->expected_income]);
        app(OfficeMaintenanceService::class)->disable();
        $this->actingAs($partner)->getJson('/api/v1/dashboard')->assertOk()
            ->assertJsonPath('payouts.bonuses', ['cashback' => '30.00', 'invite' => '0.00', 'binary' => '0.00', 'pool' => '0.00', 'source' => 'projection']);

        $this->settle('2026-11-08');

        $this->assertSame(['30.00', '0.00'], [$partner->fresh()->gift_balance, $partner->fresh()->expected_income]);
        $this->assertSame('0.00', $referral->fresh()->expected_income);
    }

    public function test_cashback_needs_an_active_program_on_the_eighth(): void
    {
        [$expired, $renewed] = User::factory()->count(2)->create()->all();
        $this->activate($expired, 'B', '2026-11-01');
        $this->activate($renewed, 'B', '2026-11-01');
        $this->pv($expired, '100');
        $this->pv($renewed, '100');
        app(ProjectionService::class)->reconcile(app(ActivityPeriodService::class)->at(), [$expired->id]);
        $this->assertSame('30.00', $expired->fresh()->expected_income);
        $this->travelTo($this->tashkent('2026-11-05'));
        $this->pv($renewed, '25');

        $this->settle('2026-11-08');

        $this->assertSame('0.00', $expired->fresh()->gift_balance);
        $this->assertSame('37.50', $renewed->fresh()->gift_balance);
    }

    public function test_each_country_has_its_own_pool_and_only_partners_active_on_the_eighth_join_it(): void
    {
        $leader = function (string $market, string $branchPv, string $expiresAt = '2027-10-14'): User {
            $leader = User::factory()->create(['market' => $market, 'current_rank' => PartnerRank::Silver->value]);
            $this->activate($leader, 'B', $expiresAt);
            foreach (range(1, 3) as $branch) {
                $this->pv(User::factory()->create(['market' => $market, 'sponsor_id' => $leader->id]), $branchPv);
            }

            return $leader;
        };
        $uz = $leader('UZ', '1000');
        $kz = $leader('KZ', '700');
        $expired = $leader('UZ', '1000', '2026-11-07');
        $banned = $leader('KZ', '800');
        $banned->forceFill(['banned_at' => now()])->save();
        // Not enough to become active: the purchase is not part of any fund.
        $this->pv(User::factory()->create(['market' => 'UZ']), '24');

        $run = $this->settle('2026-11-08');

        $this->assertDatabaseHas('pool_bonus_funds', ['bonus_settlement_id' => $run->id, 'market' => 'UZ', 'rank' => 3, 'company_pv' => '6000.00', 'fund' => '120.00', 'participants' => 1, 'share' => '120.00']);
        $this->assertDatabaseHas('pool_bonus_funds', ['bonus_settlement_id' => $run->id, 'market' => 'KZ', 'rank' => 3, 'company_pv' => '4500.00', 'fund' => '90.00', 'participants' => 1, 'share' => '90.00']);
        $this->assertSame(['120.00', '90.00', '0.00', '0.00'], [$uz->fresh()->balance, $kz->fresh()->balance, $expired->fresh()->balance, $banned->fresh()->balance]);
        $this->assertSame('210.00', $run->totals['pool']);
    }
}
