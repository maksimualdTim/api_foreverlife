<?php

declare(strict_types=1);

namespace Tests\Feature\Services\Tree;

use App\Models\User;
use App\Services\Tree\StatusService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class StatusServiceTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_status_progress_uses_smaller_branch_and_only_personally_sponsored_partners_with_required_rank(): void
    {
        $owner = User::factory()->create();
        DB::table('binary_tree_nodes')->insert(['user_id' => $owner->id]);
        DB::table('binary_tree_volumes')->insert(['user_id' => $owner->id, 'left_volume_with_upgrade' => '6000.01', 'right_volume_with_upgrade' => '1500.25']);
        foreach ([0, 1, 2] as $rank) {
            $partner = User::factory()->create(['sponsor_id' => $owner->id, 'current_rank' => $rank]);
            DB::table('user_rank_history')->insert(['user_id' => $partner->id, 'rank' => $rank, 'awarded_at' => now()]);
        }
        $outside = User::factory()->create();
        DB::table('user_rank_history')->insert(['user_id' => $outside->id, 'rank' => 9, 'awarded_at' => now()]);
        $result = app(StatusService::class)->getOverview($owner->id);
        $statuses = collect($result['statuses'])->keyBy('code');
        $this->assertSame('1500.25', $statuses['leader']['volume']['current']);
        $this->assertSame(3, $statuses['bronze']['partners']['current']);
        $this->assertSame(2, $statuses['silver']['partners']['current']);
        $this->assertSame(1, $statuses['gold']['partners']['current']);
        $this->assertNotContains($outside->public_id, array_column($statuses['bronze']['partners']['items'], 'publicId'));
    }

    #[TestWith([-1, 'none', 0, false, false])]
    #[TestWith([null, 'none', 0, false, false])]
    #[TestWith([0, 'partner', 1, true, false])]
    #[TestWith([1, 'leader', 1, true, true])]
    public function test_overview_displays_the_saved_rank_and_requires_a_purchase_to_become_partner(
        ?int $rank, string $code, int $purchases, bool $partnerAchieved, bool $leaderAchieved,
    ): void {
        $owner = User::factory()->create(['current_rank' => $rank]);

        $result = app(StatusService::class)->getOverview($owner->id);

        $statuses = collect($result['statuses'])->keyBy('code');
        $this->assertSame($code, $result['currentStatus']['code']);
        $this->assertSame(['current' => $purchases, 'required' => 1], $statuses['partner']['purchase']);
        $this->assertSame($partnerAchieved, $statuses['partner']['achieved']);
        $this->assertSame($leaderAchieved, $statuses['leader']['achieved']);
    }

    public function test_branch_volumes_do_not_award_partner_status_before_the_first_purchase(): void
    {
        $owner = User::factory()->create(['current_rank' => -1]);
        DB::table('binary_tree_nodes')->insert(['user_id' => $owner->id]);
        DB::table('binary_tree_volumes')->insert(['user_id' => $owner->id,
            'left_volume_with_upgrade' => '1000000', 'right_volume_with_upgrade' => '1000000']);

        $result = app(StatusService::class)->getOverview($owner->id);

        $this->assertSame('none', $result['currentStatus']['code']);
        $this->assertNotContains(true, array_column($result['statuses'], 'achieved'));
    }

    public function test_unpurchased_referrals_are_not_counted_as_partners_despite_historical_rank(): void
    {
        $owner = User::factory()->create(['current_rank' => 0]);
        $unpaid = User::factory()->create(['sponsor_id' => $owner->id, 'current_rank' => -1]);
        $paid = User::factory()->create(['sponsor_id' => $owner->id, 'current_rank' => 0]);
        DB::table('user_rank_history')->insert(['user_id' => $unpaid->id, 'rank' => 9, 'awarded_at' => now()]);

        $result = app(StatusService::class)->getOverview($owner->id);

        $statuses = collect($result['statuses'])->keyBy('code');
        $this->assertSame(1, $statuses['bronze']['partners']['current']);
        $this->assertSame([$paid->public_id], array_column($statuses['bronze']['partners']['items'], 'publicId'));
    }

    public function test_cabinet_status_page_exposes_an_unachieved_purchase_requirement_for_unpaid_user(): void
    {
        $user = User::factory()->create(['current_rank' => -1]);

        $this->actingAs($user)->getJson('/api/v1/status')->assertOk()
            ->assertJsonPath('status.currentStatus.code', 'none')
            ->assertJsonPath('status.statuses.0.achieved', false)
            ->assertJsonPath('status.statuses.0.purchase.current', 0)
            ->assertJsonPath('status.statuses.0.purchase.required', 1)
            ->assertJsonPath('status.statuses.1.achieved', false);
    }
}
