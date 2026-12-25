<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\BinaryTreeNode;
use App\Models\BonusPayout;
use App\Models\BonusSettlement;
use App\Models\OutboxEvent;
use App\Models\PaymentSetting;
use App\Models\User;
use App\Models\UserProgram;
use App\Services\ActivityPeriodService;
use App\Services\BonusSettlementService;
use App\Services\OfficeMaintenanceService;
use App\Services\OutboxService;
use App\Services\ProjectionService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\Support\CommerceFixtures;
use Tests\TestCase;

final class CommerceSettlementTest extends TestCase
{
    use CommerceFixtures;
    use LazilyRefreshDatabase;

    #[TestWith(['24', '0.00'])]
    #[TestWith(['25', '7.50'])]
    #[TestWith(['149', '44.70'])]
    #[TestWith(['150', '60.00'])]
    #[TestWith(['200', '80.00'])]
    #[TestWith(['500', '200.00'])]
    #[TestWith(['501', '250.50'])]
    #[TestWith(['600', '300.00'])]
    public function test_cashback_is_projected_without_payment_and_settlement_credits_gift_wallet_once(string $pv, string $expected): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-07 23:59:59', 'Asia/Tashkent'));
        $user = User::factory()->create();
        $this->pv($user, $pv);
        $period = app(ActivityPeriodService::class)->at();
        app(ProjectionService::class)->reconcile($period, [$user->id]);
        $this->assertDatabaseHas('user_period_activities', ['user_id' => $user->id, 'activity_period_id' => $period->id, 'cashback' => $expected]);
        $this->assertSame('0.00', $user->fresh()->gift_balance);
        $this->travelTo(CarbonImmutable::parse('2026-10-08 00:00:00', 'Asia/Tashkent'));
        config(['services.telegram.bot_token' => 'test', 'services.telegram.transfers_chat_id' => '-123']);
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/bottest/sendMessage' => Http::response(['ok' => true])]);

        $run = app(BonusSettlementService::class)->settle(CarbonImmutable::parse('2026-10-08', 'Asia/Tashkent'));
        app(BonusSettlementService::class)->settle(CarbonImmutable::parse('2026-10-08', 'Asia/Tashkent'));
        app(ProjectionService::class)->reconcile($period, [$user->id]);

        $this->assertSame($expected, $user->fresh()->gift_balance);
        $this->assertSame('0.00', $user->fresh()->balance);
        $this->assertSame('settled', $period->fresh()->status);
        $this->assertTrue(app(OfficeMaintenanceService::class)->isEnabled());
        $this->assertDatabaseCount('bonus_settlements', 1);
        $this->assertDatabaseCount('bonus_payouts', $expected === '0.00' ? 0 : 1);
        $this->assertSame($expected, $run->totals['total']);
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request): bool => str_contains($request['text'], 'Время: 08.10.2026 00:00 (Tashkent)'));
        Http::assertSent(fn (Request $request): bool => str_contains($request['text'], '• Кэшбэк (сумма): '.$expected.' у.е.') && str_contains($request['text'], '• Бинар (сумма): 0.00 у.е.') && str_contains($request['text'], '• Hamkor (сумма): 0.00 у.е.') && str_contains($request['text'], '• Итого: '.$expected.' у.е.'));
    }

    /** Step on 250 PV (8% for Start, 12% for Pro and Elite) and Hamkor on two 250 PV packages (8% and 10%). */
    #[TestWith(['A', '60.00'])]
    #[TestWith(['B', '80.00'])]
    #[TestWith(['C', '80.00'])]
    public function test_real_sponsorship_and_tree_use_effective_program_rates_and_regular_destination(string $program, string $regular): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-09-14', 'Asia/Tashkent'));
        $root = User::factory()->create();
        $left = User::factory()->create(['sponsor_id' => $root->id]);
        $right = User::factory()->create(['sponsor_id' => $root->id]);
        BinaryTreeNode::create(['user_id' => $root->id]);
        BinaryTreeNode::create(['user_id' => $left->id, 'parent_user_id' => $root->id, 'position' => 'left']);
        BinaryTreeNode::create(['user_id' => $right->id, 'parent_user_id' => $root->id, 'position' => 'right']);
        if ($program !== 'A') {
            UserProgram::factory()->create(['user_id' => $root->id, 'program' => $program, 'activated_at' => now(), 'expires_at' => '2027-06-08T00:00:00+05:00']);
        }
        $this->pv($root, '25');
        $this->pv($left, '250', package: 'B');
        $this->pv($right, '250', package: 'B');
        $period = app(ActivityPeriodService::class)->at();
        $this->travelTo(CarbonImmutable::parse('2026-10-08', 'Asia/Tashkent'));
        config(['services.telegram.bot_token' => 'test', 'services.telegram.transfers_chat_id' => '-123']);
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/bottest/sendMessage' => Http::response(['ok' => true])]);

        $run = app(BonusSettlementService::class)->settle(CarbonImmutable::parse('2026-10-08', 'Asia/Tashkent'));
        app(BonusSettlementService::class)->settle(CarbonImmutable::parse('2026-10-08', 'Asia/Tashkent'));

        $this->assertSame($regular, $root->fresh()->balance);
        $this->assertSame('7.50', $root->fresh()->gift_balance);
        $this->assertSame('0.00', DB::table('ledger_entries')->sum('amount'));
        $this->assertSame(5, BonusPayout::count());
        Http::assertSent(fn (Request $request): bool => str_contains($request['text'], '• Итого: '.$run->totals['total'].' у.е.'));
        $this->actingAs($root)->getJson('/api/v1/dashboard')->assertServiceUnavailable();
        $this->postJson('/api/v1/ru/checkout', [])->assertServiceUnavailable();
        $this->actingAs(User::factory()->create(['role' => 'admin']))->getJson('/api/v1/admin/bonuses')->assertOk();
        $this->travelTo(CarbonImmutable::parse('2026-10-14', 'Asia/Tashkent'));
        $next = app(ActivityPeriodService::class)->at();
        app(ProjectionService::class)->reconcile($next, [$root->id]);
        $this->assertDatabaseHas('user_period_activities', ['user_id' => $root->id, 'activity_period_id' => $next->id, 'left_pv' => '0', 'right_pv' => '0']);
        $this->assertDatabaseHas('binary_tree_volumes', ['user_id' => $root->id, 'left_volume_with_upgrade' => '250', 'right_volume_with_upgrade' => '250']);
    }

    public function test_partial_failure_freezes_final_values_and_resumes_without_duplicate_wallet_entries_or_notifications(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-09-14', 'Asia/Tashkent'));
        $first = User::factory()->create();
        $second = User::factory()->create();
        $this->pv($first, '25');
        $this->pv($second, '25');
        $period = app(ActivityPeriodService::class)->at();
        $this->travelTo(CarbonImmutable::parse('2026-10-08', 'Asia/Tashkent'));
        config(['services.telegram.bot_token' => 'test', 'services.telegram.transfers_chat_id' => '-123']);
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/bottest/sendMessage' => Http::response(['ok' => true])]);
        $fail = true;
        BonusPayout::creating(function (BonusPayout $payout) use ($second, &$fail): void {
            if ($payout->user_id === $second->id && $fail) {
                $fail = false;
                throw new RuntimeException('Interrupted batch');
            }
        });
        try {
            app(BonusSettlementService::class)->settle(CarbonImmutable::parse('2026-10-08', 'Asia/Tashkent'));
            $this->fail('Settlement should have stopped.');
        } catch (RuntimeException $e) {
            $this->assertSame('Interrupted batch', $e->getMessage());
        }
        $this->assertSame('7.50', $first->fresh()->gift_balance);
        $this->assertSame('0.00', $second->fresh()->gift_balance);
        $this->assertTrue(app(OfficeMaintenanceService::class)->isEnabled());
        app(ProjectionService::class)->reconcile($period, [$second->id]);
        $this->travel(24)->minutes();
        $this->travel(54)->seconds();

        $run = app(BonusSettlementService::class)->settle(CarbonImmutable::parse('2026-10-08', 'Asia/Tashkent'));

        $this->assertSame('15.00', $run->totals['total']);
        $this->assertSame('7.50', $second->fresh()->gift_balance);
        $this->assertDatabaseCount('ledger_entries', 4);
        $this->assertDatabaseCount('notifications', 2);
        $this->assertDatabaseCount('bonus_payouts', 2);
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request): bool => str_contains($request['text'], 'Длительность: 24m54s'));
    }

    public function test_telegram_failure_does_not_undo_payouts_and_pending_lifecycle_messages_recover_in_order(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-09-14', 'Asia/Tashkent'));
        $user = User::factory()->create();
        $this->pv($user, '25');
        $period = app(ActivityPeriodService::class)->at();
        $this->travelTo(CarbonImmutable::parse('2026-10-08', 'Asia/Tashkent'));
        config(['services.telegram.bot_token' => 'test', 'services.telegram.transfers_chat_id' => '-123']);
        Http::preventStrayRequests();
        $healthy = false;
        Http::fake(['https://api.telegram.org/bottest/sendMessage' => function () use (&$healthy) {
            return Http::response(['ok' => $healthy], $healthy ? 200 : 400);
        }]);
        app(BonusSettlementService::class)->settle(CarbonImmutable::parse('2026-10-08', 'Asia/Tashkent'));
        $this->assertSame('7.50', $user->fresh()->gift_balance);
        $this->assertSame('settled', $period->fresh()->status);
        $this->assertTrue(app(OfficeMaintenanceService::class)->isEnabled());
        $this->assertSame(2, OutboxEvent::whereNull('processed_at')->count());
        $this->travel(60)->seconds();
        $healthy = true;
        foreach (OutboxEvent::orderBy('id')->get() as $event) {
            app(OutboxService::class)->process($event->id);
        }
        $this->assertSame(0, OutboxEvent::whereNull('processed_at')->count());
        $this->assertDatabaseCount('bonus_payouts', 1);
    }

    public function test_future_or_unscheduled_runs_cannot_start_and_incomplete_run_cannot_be_unlocked(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-14 10:00', 'Asia/Tashkent'));
        $period = app(ActivityPeriodService::class)->at();
        foreach (['2026-10-16', '2026-10-15'] as $date) {
            try {
                app(BonusSettlementService::class)->settle(CarbonImmutable::parse($date, 'Asia/Tashkent'));
                $this->fail('A future or unscheduled run settled.');
            } catch (ValidationException) {
                $this->assertFalse(app(OfficeMaintenanceService::class)->isEnabled());
            }
        }
        $run = BonusSettlement::factory()->create(['activity_period_id' => $period->id]);
        app(OfficeMaintenanceService::class)->enable();
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->patchJson('/api/v1/admin/settings/maintenance', ['enabled' => false, 'message' => 'Ready'])->assertJsonValidationErrors('enabled');
        $run->update(['completed_at' => now()]);
        $this->patchJson('/api/v1/admin/settings/maintenance', ['enabled' => false, 'message' => 'Ready'])->assertOk();
        $this->assertFalse(app(OfficeMaintenanceService::class)->isEnabled());
    }

    #[TestWith(['2026-10-01 00:00', '2026-10-01 00:00'])]
    #[TestWith(['2026-10-07 23:59', '2026-10-01 00:00'])]
    #[TestWith(['2026-10-08 00:00', '2026-10-08 00:00'])]
    #[TestWith(['2026-10-15 23:59', '2026-10-08 00:00'])]
    #[TestWith(['2026-10-16 08:00', '2026-10-16 00:00'])]
    #[TestWith(['2026-10-31 23:59', '2026-10-24 00:00'])]
    public function test_accrual_runs_fall_on_the_first_eighth_sixteenth_and_twenty_fourth(string $now, string $expected): void
    {
        $runAt = app(BonusSettlementService::class)->scheduledRunAt(CarbonImmutable::parse($now, 'Asia/Tashkent'));

        $this->assertSame($expected, $runAt->setTimezone('Asia/Tashkent')->format('Y-m-d H:i'));
    }

    public function test_gift_counts_only_pv_bought_while_a_program_was_active_and_only_on_the_eighth(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-09-10', 'Asia/Tashkent'));
        $user = User::factory()->create();
        // An order of 20 PV does not activate the Start program and is never counted; an order of 25 PV does, and from then on PV counts.
        $this->pv($user, '20');
        $this->travel(1)->day();
        $this->pv($user, '25');
        $this->travel(1)->day();
        $this->pv($user, '150');
        $this->assertDatabaseHas('user_programs', ['user_id' => $user->id, 'program' => 'A']);
        // After the Start program ends (one month later) small orders do not count again.
        $this->travelTo(CarbonImmutable::parse('2026-10-12', 'Asia/Tashkent'));
        $this->pv($user, '10');
        config(['services.telegram.bot_token' => 'test', 'services.telegram.transfers_chat_id' => '-123']);
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/bottest/sendMessage' => Http::response(['ok' => true])]);
        $this->travelTo(CarbonImmutable::parse('2026-10-01', 'Asia/Tashkent'));
        app(BonusSettlementService::class)->settle(now());
        $this->assertSame('0.00', $user->fresh()->gift_balance);

        $this->travelTo(CarbonImmutable::parse('2026-10-08', 'Asia/Tashkent'));
        app(BonusSettlementService::class)->settle(now());
        // 25 + 150 PV at the 40% tier; the 20 PV bought before activation is excluded.
        $this->assertSame('70.00', $user->fresh()->gift_balance);

        $this->travelTo(CarbonImmutable::parse('2026-11-08', 'Asia/Tashkent'));
        app(BonusSettlementService::class)->settle(now());
        $this->assertSame('70.00', $user->fresh()->gift_balance);
    }

    public function test_maintenance_failure_prevents_projection_payouts_and_telegram_messages(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-09-14', 'Asia/Tashkent'));
        $user = User::factory()->create();
        $this->pv($user, '25');
        $period = app(ActivityPeriodService::class)->at();
        $this->travelTo(CarbonImmutable::parse('2026-10-08', 'Asia/Tashkent'));
        Http::preventStrayRequests();
        PaymentSetting::updating(function (PaymentSetting $setting): void {
            if ($setting->office_maintenance_enabled) {
                throw new RuntimeException('Maintenance storage unavailable');
            }
        });
        try {
            app(BonusSettlementService::class)->settle(CarbonImmutable::parse('2026-10-08', 'Asia/Tashkent'));
            $this->fail('Payouts started without maintenance.');
        } catch (RuntimeException $e) {
            $this->assertSame('Maintenance storage unavailable', $e->getMessage());
        }
        $this->assertDatabaseCount('bonus_payouts', 0);
        $this->assertDatabaseCount('bonus_settlements', 0);
        $this->assertDatabaseCount('outbox_events', 0);
        $this->assertSame('open', $period->fresh()->status);
        $this->assertSame('0.00', $user->fresh()->gift_balance);
        Http::assertNothingSent();
    }

    public function test_final_settlement_rebuilds_stale_projections_from_authoritative_purchases(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-09-14', 'Asia/Tashkent'));
        $user = User::factory()->create();
        $this->pv($user, '25');
        $period = app(ActivityPeriodService::class)->at();
        app(ProjectionService::class)->reconcile($period, [$user->id]);
        $this->pv($user, '125');
        $this->assertDatabaseHas('user_period_activities', ['user_id' => $user->id, 'cashback' => '7.50']);
        $this->travelTo(CarbonImmutable::parse('2026-10-08', 'Asia/Tashkent'));
        config(['services.telegram.bot_token' => 'test', 'services.telegram.transfers_chat_id' => '-123']);
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/bottest/sendMessage' => Http::response(['ok' => true])]);
        app(BonusSettlementService::class)->settle(CarbonImmutable::parse('2026-10-08', 'Asia/Tashkent'));
        $this->assertSame('60.00', $user->fresh()->gift_balance);
        $this->assertDatabaseHas('bonus_payouts', ['user_id' => $user->id, 'amount' => '60.00']);
        Http::assertSentCount(2);
    }
}
