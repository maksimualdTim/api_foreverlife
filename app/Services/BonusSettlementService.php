<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\WalletType;
use App\Models\ActivityPeriod;
use App\Models\BonusAccrual;
use App\Models\BonusPayout;
use App\Models\BonusSettlement;
use App\Models\Notification;
use App\Models\OutboxEvent;
use App\Models\PoolBonusFund;
use App\Models\User;
use App\Services\Wallet\WalletPostingService;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Scheduled bonus accrual: the step (binary) and Hamkor (stored as "invite") bonuses on the 1st, 8th, 16th and 24th of every month, and
 * the gift bonus (cashback) and the pool bonus only on the 8th, for the 8th-to-8th window that just ended. The step and Hamkor
 * bonuses of one accrual are limited together by the partner's package.
 */
final class BonusSettlementService
{
    /** @var list<int> */
    public const STEP_DAYS = [1, 8, 16, 24];

    public const GIFT_DAY = 8;

    public function __construct(private readonly OfficeMaintenanceService $maintenance, private readonly ActivityPeriodService $periods, private readonly BonusAccrualCalculator $calculator,
        private readonly ProjectionService $projections, private readonly WalletPostingService $wallets, private readonly OutboxService $outbox,
        private readonly PoolBonusCalculator $pool, private readonly ProgramService $programs) {}

    /** The latest scheduled run moment (00:00 Tashkent on an accrual day) at or before the given time. */
    public function scheduledRunAt(?DateTimeInterface $at = null): CarbonImmutable
    {
        $day = ($at === null ? CarbonImmutable::now(ActivityPeriodService::TIMEZONE) : CarbonImmutable::instance($at)->setTimezone(ActivityPeriodService::TIMEZONE))->startOfDay();
        while (! in_array($day->day, self::STEP_DAYS, true)) {
            $day = $day->subDay();
        }

        return $day->utc();
    }

    public function isScheduledRun(DateTimeInterface $at): bool
    {
        return $this->scheduledRunAt($at)->equalTo($at);
    }

    public function settle(DateTimeInterface $runAt): ?BonusSettlement
    {
        $runAt = CarbonImmutable::instance($runAt)->utc();
        if (! $this->isScheduledRun($runAt)) {
            throw ValidationException::withMessages(['run_at' => __('commerce.requestInvalid')]);
        }
        if ($runAt->isFuture()) {
            throw ValidationException::withMessages(['period' => __('commerce.openPeriod')]);
        }
        $completed = BonusSettlement::where('run_at', $runAt)->whereNotNull('completed_at')->first();
        if ($completed !== null) {
            return $completed;
        }
        if (! DB::selectOne("SELECT pg_try_advisory_lock(hashtextextended('bonus-settlement', 0)) AS acquired")->acquired) {
            return null;
        }
        $run = null;
        try {
            $run = DB::transaction(function () use ($runAt): BonusSettlement {
                $run = BonusSettlement::where('run_at', $runAt)->lockForUpdate()->first();
                if ($run?->completed_at !== null) {
                    return $run;
                }
                $this->maintenance->enable();
                if (! $this->maintenance->isEnabled()) {
                    throw new RuntimeException('Maintenance could not be enabled.');
                }
                if ($run === null) {
                    $run = BonusSettlement::create(['run_at' => $runAt, 'activity_period_id' => $this->periods->at($runAt->subSecond())->id, 'started_at' => now()]);
                    $this->outbox->record('settlement:'.$run->id.':started', 'settlement_started', ['settlement_id' => $run->id]);
                }

                return $run;
            });
            if ($run->completed_at !== null) {
                return $run;
            }
            $this->deliver($run, 'started');
            if ($run->calculated_at === null) {
                DB::transaction(function () use ($run): void {
                    $this->calculate($run);
                    $run->update(['calculated_at' => now()]);
                });
            }
            $this->pay($run);
            DB::transaction(function () use ($run, $runAt): void {
                $totals = ['cashback' => '0.00', 'binary' => '0.00', 'invite' => '0.00', 'pool' => '0.00'];
                foreach (BonusPayout::where('bonus_settlement_id', $run->id)->selectRaw('type, SUM(amount) AS total')->groupBy('type')->get() as $row) {
                    $totals[$row->type] = (string) BigDecimal::of($row->total)->toScale(2);
                }
                $totals['total'] = (string) BigDecimal::of($totals['cashback'])->plus($totals['binary'])->plus($totals['invite'])->plus($totals['pool'])->toScale(2);
                $run->update(['completed_at' => now(), 'totals' => $totals, 'last_error' => null]);
                if ($this->isGiftRun($runAt)) {
                    ActivityPeriod::whereKey($run->activity_period_id)->update(['status' => 'settled']);
                }
                $this->outbox->record('settlement:'.$run->id.':expected_income', 'expected_income', ['settlement_id' => $run->id]);
                $this->outbox->record('settlement:'.$run->id.':completed', 'settlement_completed', ['settlement_id' => $run->id]);
                if (BonusPayout::where('bonus_settlement_id', $run->id)->where('type', 'pool')->exists()) {
                    $this->outbox->record('settlement:'.$run->id.':pool_report', 'pool_report', ['settlement_id' => $run->id]);
                }
            });
            $this->deliver($run, 'expected_income');
            $this->deliver($run, 'completed');
            if (OutboxEvent::where('event_key', 'settlement:'.$run->id.':pool_report')->exists()) {
                $this->deliver($run, 'pool_report');
            }

            return $run->fresh();
        } catch (Throwable $exception) {
            $run?->update(['last_error' => $exception->getMessage()]);
            throw $exception;
        } finally {
            DB::select("SELECT pg_advisory_unlock(hashtextextended('bonus-settlement', 0))");
        }
    }

    private function isGiftRun(CarbonImmutable $runAt): bool
    {
        return $runAt->setTimezone(ActivityPeriodService::TIMEZONE)->day === self::GIFT_DAY;
    }

    /** Freezes this run's bonus lines and marks the paid and the burned step volume, all in the caller's transaction. */
    private function calculate(BonusSettlement $run): void
    {
        $runAt = $run->run_at;
        foreach ($this->calculator->binary(null, $runAt, lock: true) as $userId => $line) {
            BonusAccrual::create(['bonus_settlement_id' => $run->id, 'user_id' => $userId, 'type' => 'binary', 'amount' => $line['amount'], 'calculation' => $line]);
            DB::table('binary_tree_volumes')->where('user_id', $userId)->update(['step_paid_volume' => $line['matched'], 'updated_at' => now()]);
        }
        foreach ($this->calculator->burnedStepVolumes($runAt) as $userId => $volumes) {
            DB::table('step_volume_burns')->insert(['bonus_settlement_id' => $run->id, 'user_id' => $userId, 'left_volume' => $volumes['left'], 'right_volume' => $volumes['right'],
                'paid_volume' => $volumes['paid'], 'burned_volume' => $volumes['volume'], 'created_at' => now()]);
            DB::table('binary_tree_volumes')->where('user_id', $userId)->update(['step_paid_volume' => $volumes['matched'], 'updated_at' => now()]);
        }
        foreach ($this->calculator->invites(null, $runAt) as $line) {
            BonusAccrual::create(['bonus_settlement_id' => $run->id, 'user_id' => $line['sponsor_id'], 'type' => 'invite', 'amount' => $line['amount'],
                'order_item_id' => $line['order_item_id'], 'calculation' => $line]);
        }
        foreach ($this->calculator->legacyHamkor(null, lock: true) as $balance) {
            BonusAccrual::create(['bonus_settlement_id' => $run->id, 'user_id' => $balance->user_id, 'type' => 'invite', 'amount' => $balance->amount,
                'calculation' => ['legacy_hamkor_balance_id' => $balance->id, 'market' => $balance->market, 'source' => $balance->source, 'legacy_id' => $balance->legacy_id, 'amount' => $balance->amount]]);
            DB::table('legacy_hamkor_balances')->where('id', $balance->id)->update(['bonus_settlement_id' => $run->id]);
        }
        $this->limitPayouts($run);
        if ($this->isGiftRun($runAt)) {
            $period = ActivityPeriod::findOrFail($run->activity_period_id);
            // The 8th closes the 8th-to-8th window: rebuild its activity and rank volume from purchases before it is frozen.
            $this->projections->reconcile($period, final: true);
            foreach ($this->calculator->gift(null, $period->starts_at, $period->ends_at, $period->cashback_tiers ?? []) as $userId => $line) {
                BonusAccrual::create(['bonus_settlement_id' => $run->id, 'user_id' => $userId, 'type' => 'cashback', 'amount' => $line['amount'], 'calculation' => $line]);
            }
            $this->calculatePool($run, $period);
        }
    }

    /**
     * Records what this run's step and Hamkor bonuses exceed the payout limit of the partner's package by; that part is never paid.
     * The step bonus is paid first. A partner whose program ended while the Hamkor bonus waited for an unban is limited by the package it was earned with.
     */
    private function limitPayouts(BonusSettlement $run): void
    {
        $accruals = BonusAccrual::where('bonus_settlement_id', $run->id)->whereIn('type', ['binary', 'invite'])
            ->orderByRaw("CASE type WHEN 'binary' THEN 0 ELSE 1 END")->orderBy('id')->get()->groupBy('user_id');
        $programs = $this->programs->activeAt($accruals->keys()->all(), $run->run_at);
        foreach ($accruals as $userId => $lines) {
            $program = $programs[$userId]->program ?? $lines->max(fn (BonusAccrual $line): ?string => $line->calculation['program'] ?? null);
            foreach ($this->calculator->withinPayoutLimit($program, $lines->pluck('amount')->all()) as $index => $paid) {
                $overLimit = BigDecimal::of($lines[$index]->amount)->minus($paid);
                if ($overLimit->isPositive()) {
                    $lines[$index]->update(['over_limit_amount' => (string) $overLimit]);
                }
            }
        }
    }

    /** Freezes every tier's pool fund of each network and an equal share of it for each qualified partner. */
    private function calculatePool(BonusSettlement $run, ActivityPeriod $period): void
    {
        $pool = $this->pool->calculate($period);
        $this->projections->storePool($period, $this->pool->shares($pool['markets']));
        foreach ($pool['markets'] as $market => ['company_pv' => $companyPv, 'tiers' => $tiers]) {
            foreach ($tiers as $tier) {
                PoolBonusFund::create(['bonus_settlement_id' => $run->id, 'activity_period_id' => $period->id, 'market' => $market, 'rank' => $tier['rank'], 'minimum_branch_pv' => $tier['minimum'],
                    'rate' => $tier['rate'], 'company_pv' => $companyPv, 'fund' => $tier['fund'], 'participants' => count($tier['participants']), 'share' => $tier['share']]);
                if (! BigDecimal::of($tier['share'])->isPositive()) {
                    continue;
                }
                foreach ($tier['participants'] as $userId) {
                    $partner = $pool['partners'][$userId];
                    BonusAccrual::create(['bonus_settlement_id' => $run->id, 'user_id' => $userId, 'type' => 'pool', 'amount' => $tier['share'], 'calculation' => [
                        'market' => $market, 'tier' => $tier['rank'], 'status' => $partner['rank'], 'minimum' => $tier['minimum'], 'rate' => $tier['rate'], 'company_pv' => $companyPv,
                        'fund' => $tier['fund'], 'participants' => count($tier['participants']), 'branches' => $partner['branches'], 'amount' => $tier['share']]]);
                }
            }
        }
    }

    /** Credits each user's accruals of one type, without what is over the payout limit, as a single payout; safe to resume after a partial failure. */
    private function pay(BonusSettlement $run): void
    {
        $groups = BonusAccrual::where('bonus_settlement_id', $run->id)->groupBy('user_id', 'type')->orderBy('user_id')->orderBy('type')
            ->selectRaw('user_id, type, SUM(amount - over_limit_amount) AS amount, SUM(over_limit_amount) AS over_limit_amount')->havingRaw('SUM(amount - over_limit_amount) > 0')->get();
        foreach ($groups as $group) {
            $type = $group->type;
            $amount = (string) BigDecimal::of($group->amount)->toScale(2);
            DB::transaction(function () use ($run, $group, $type, $amount): void {
                $user = User::whereKey($group->user_id)->lockForUpdate()->firstOrFail();
                $existing = BonusPayout::where('bonus_settlement_id', $run->id)->where('user_id', $user->id)->where('type', $type)->first();
                if ($existing !== null) {
                    if (BigDecimal::of($existing->amount)->compareTo($amount) !== 0) {
                        throw new RuntimeException('An immutable payout differs from the frozen accruals.');
                    }

                    return;
                }
                $wallet = $type === 'cashback' ? WalletType::GiftBalance : WalletType::RegularBalance;
                $posting = $this->wallets->post($user, $wallet, $amount, $type.'_bonus', 'run:'.$run->id.':'.$user->id, ['bonus_settlement_id' => $run->id, 'activity_period_id' => $run->activity_period_id]);
                $calculation = BonusAccrual::where('bonus_settlement_id', $run->id)->where('user_id', $user->id)->where('type', $type)->orderBy('id')->pluck('calculation')->all();
                $payout = BonusPayout::create(['activity_period_id' => $run->activity_period_id, 'bonus_settlement_id' => $run->id, 'user_id' => $user->id, 'type' => $type,
                    'amount' => $amount, 'ledger_transaction_id' => $posting->id, 'calculation' => ['run_at' => $run->run_at->toISOString(), 'over_limit' => $group->over_limit_amount, 'lines' => $calculation]]);
                Notification::create(['user_id' => $user->id, 'type' => $type.'_bonus_credited', 'title' => 'Начислен бонус',
                    'message' => sprintf('%s: %s у.е.', ['cashback' => 'Кэшбэк', 'invite' => 'Hamkor бонус', 'binary' => 'Бинар', 'pool' => 'Pool-бонус'][$type], $amount),
                    'data' => ['payout_id' => $payout->id, 'wallet' => $wallet->value, 'url' => '/office/balance'], 'created_at' => now()]);
            }, attempts: 3);
        }
    }

    private function deliver(BonusSettlement $run, string $phase): void
    {
        try {
            $this->outbox->process(OutboxEvent::where('event_key', 'settlement:'.$run->id.':'.$phase)->firstOrFail()->id);
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
