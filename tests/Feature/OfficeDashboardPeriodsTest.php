<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ActivityPeriod;
use App\Models\BonusPayout;
use App\Models\OutboxEvent;
use App\Models\User;
use App\Models\UserPeriodActivity;
use App\Models\UserProgram;
use App\Services\ActivityPeriodService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

final class OfficeDashboardPeriodsTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-10-16 12:00:00', 'Asia/Tashkent'));
    }

    public function test_current_period_shows_the_projection_and_the_users_periods(): void
    {
        $user = User::factory()->create();
        UserProgram::factory()->create(['user_id' => $user->id]);
        $current = app(ActivityPeriodService::class)->at();
        $past = $this->period('2026-09-08', '2026-10-08', 'settled');
        $this->period('2026-08-08', '2026-09-08', 'settled');
        UserPeriodActivity::factory()->create(['user_id' => $user->id, 'activity_period_id' => $past->id]);
        UserPeriodActivity::factory()->create(['user_id' => $user->id, 'activity_period_id' => $current->id,
            'cashback' => '10.00', 'invite' => '5.00', 'binary' => '20.50', 'left_pv' => '100.00', 'right_pv' => '250.00']);

        $this->actingAs($user)->getJson('/api/v1/dashboard')->assertOk()
            ->assertJsonPath('payouts.isCurrent', true)
            ->assertJsonPath('payouts.period.id', $current->id)
            ->assertJsonPath('payouts.period.month', 10)
            ->assertJsonPath('payouts.period.year', 2026)
            ->assertJsonPath('payouts.bonuses', ['cashback' => '10.00', 'invite' => '5.00', 'binary' => '20.50', 'pool' => '0.00', 'source' => 'projection'])
            ->assertJsonPath('payouts.activity.left_pv', '100.00')
            ->assertJsonPath('payouts.activity.right_pv', '250.00')
            ->assertJsonCount(2, 'payouts.periods')
            ->assertJsonPath('payouts.periods.0.id', $current->id)
            ->assertJsonPath('payouts.periods.1.id', $past->id)
            ->assertJsonPath('payouts.periods.1.month', 9)
            ->assertJsonPath('payouts.periods.1.year', 2026);
    }

    public function test_settled_past_period_shows_the_actual_payouts(): void
    {
        $user = User::factory()->create();
        $past = $this->period('2026-09-08', '2026-10-08', 'settled');
        UserPeriodActivity::factory()->create(['user_id' => $user->id, 'activity_period_id' => $past->id,
            'cashback' => '1.00', 'invite' => '2.00', 'binary' => '3.00', 'left_pv' => '40.00', 'right_pv' => '60.00']);
        BonusPayout::factory()->create(['activity_period_id' => $past->id, 'user_id' => $user->id, 'type' => 'cashback', 'amount' => '7.50']);
        BonusPayout::factory()->create(['activity_period_id' => $past->id, 'user_id' => $user->id, 'type' => 'binary', 'amount' => '12.00']);
        BonusPayout::factory()->create(['activity_period_id' => $past->id, 'type' => 'invite', 'amount' => '99.00']);

        $this->actingAs($user)->getJson('/api/v1/dashboard?period='.$past->id)->assertOk()
            ->assertJsonPath('payouts.isCurrent', false)
            ->assertJsonPath('payouts.period.id', $past->id)
            ->assertJsonPath('payouts.period.status', 'settled')
            ->assertJsonPath('payouts.bonuses', ['cashback' => '7.50', 'invite' => '0.00', 'binary' => '12.00', 'pool' => '0.00', 'source' => 'payouts'])
            ->assertJsonPath('payouts.activity.left_pv', '40.00')
            ->assertJsonPath('payouts.activity.right_pv', '60.00')
            ->assertJsonCount(2, 'payouts.periods');
    }

    public function test_settled_past_period_without_payouts_falls_back_to_the_period_activity(): void
    {
        $user = User::factory()->create();
        $past = $this->period('2026-09-08', '2026-10-08', 'settled');
        UserPeriodActivity::factory()->create(['user_id' => $user->id, 'activity_period_id' => $past->id, 'cashback' => '0.00', 'invite' => '0.00', 'binary' => '0.00']);

        $this->actingAs($user)->getJson('/api/v1/dashboard?period='.$past->id)->assertOk()
            ->assertJsonPath('payouts.period.id', $past->id)
            ->assertJsonPath('payouts.bonuses', ['cashback' => '0.00', 'invite' => '0.00', 'binary' => '0.00', 'pool' => '0.00', 'source' => 'projection']);
    }

    public function test_unsettled_past_period_shows_its_projection_without_queueing_a_recalculation(): void
    {
        $user = User::factory()->create();
        $past = $this->period('2026-09-08', '2026-10-08', 'calculating');
        UserPeriodActivity::factory()->create(['user_id' => $user->id, 'activity_period_id' => $past->id,
            'cashback' => '4.00', 'invite' => '6.00', 'binary' => '8.00', 'left_pv' => '10.00', 'right_pv' => '20.00']);
        $older = $this->period('2026-08-08', '2026-09-08', 'open');

        $this->actingAs($user)->getJson('/api/v1/dashboard?period='.$past->id)->assertOk()
            ->assertJsonPath('payouts.isCurrent', false)
            ->assertJsonPath('payouts.period.id', $past->id)
            ->assertJsonPath('payouts.bonuses', ['cashback' => '4.00', 'invite' => '6.00', 'binary' => '8.00', 'pool' => '0.00', 'source' => 'projection'])
            ->assertJsonPath('payouts.activity.right_pv', '20.00');

        $this->actingAs($user)->getJson('/api/v1/dashboard?period='.$older->id)->assertOk()
            ->assertJsonPath('payouts.period.id', $older->id)
            ->assertJsonPath('payouts.activity', null)
            ->assertJsonPath('payouts.bonuses', ['cashback' => '0.00', 'invite' => '0.00', 'binary' => '0.00', 'pool' => '0.00', 'source' => 'projection'])
            ->assertJsonPath('payouts.periods.1.id', $past->id)
            ->assertJsonPath('payouts.periods.2.id', $older->id);

        $this->assertSame(0, OutboxEvent::where('event_key', 'like', 'projection:dashboard:'.$past->id.':%')->count());
        $this->assertSame(0, OutboxEvent::where('event_key', 'like', 'projection:dashboard:'.$older->id.':%')->count());
    }

    #[TestWith(['abc'])]
    #[TestWith(['999999999'])]
    #[TestWith(['-1'])]
    #[TestWith(['future'])]
    public function test_invalid_or_future_period_falls_back_to_the_current_period(string $requested): void
    {
        $user = User::factory()->create();
        $current = app(ActivityPeriodService::class)->at();
        $future = $this->period('2026-11-08', '2026-12-08', 'open');

        $this->actingAs($user)->getJson('/api/v1/dashboard?period='.($requested === 'future' ? $future->id : $requested))->assertOk()
            ->assertJsonPath('payouts.isCurrent', true)
            ->assertJsonPath('payouts.period.id', $current->id)
            ->assertJsonCount(1, 'payouts.periods');
    }

    private function period(string $start, string $end, string $status): ActivityPeriod
    {
        return ActivityPeriod::factory()->create([
            'starts_at' => CarbonImmutable::parse($start, 'Asia/Tashkent')->utc(),
            'ends_at' => CarbonImmutable::parse($end, 'Asia/Tashkent')->utc(),
            'status' => $status,
        ]);
    }
}
