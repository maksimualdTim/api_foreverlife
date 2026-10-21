<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\WalletType;
use App\Models\ActivityPeriod;
use App\Models\BonusPayout;
use App\Models\BonusSettlement;
use App\Models\Notification;
use App\Models\OutboxEvent;
use App\Models\User;
use App\Models\UserPeriodActivity;
use App\Services\Wallet\WalletPostingService;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

final class BonusSettlementService
{
    public function __construct(private readonly OfficeMaintenanceService $maintenance, private readonly ProjectionService $projections, private readonly WalletPostingService $wallets, private readonly OutboxService $outbox) {}

    public function settle(ActivityPeriod $period): ?BonusSettlement
    {
        if ($period->ends_at->isFuture()) {
            throw ValidationException::withMessages(['period' => __('commerce.openPeriod')]);
        }
        if ($period->fresh()->status === 'settled') {
            return BonusSettlement::where('activity_period_id', $period->id)->first();
        }
        if (! DB::selectOne("SELECT pg_try_advisory_lock(hashtextextended('bonus-settlement', 0)) AS acquired")->acquired) {
            return null;
        }
        $run = null;
        try {
            $run = DB::transaction(function () use ($period): BonusSettlement {
                $locked = ActivityPeriod::whereKey($period->id)->lockForUpdate()->firstOrFail();
                if ($locked->status === 'settled') {
                    return BonusSettlement::where('activity_period_id', $period->id)->firstOrFail();
                }
                $this->maintenance->enable();
                if (! $this->maintenance->isEnabled()) {
                    throw new RuntimeException('Maintenance could not be enabled.');
                }
                $locked->update(['status' => 'calculating']);
                $run = BonusSettlement::firstOrCreate(['activity_period_id' => $period->id], ['started_at' => now()]);
                $this->outbox->record('settlement:'.$run->id.':started', 'settlement_started', ['settlement_id' => $run->id]);

                return $run;
            });
            if ($run->completed_at !== null) {
                return $run;
            }
            $this->deliver($run, 'started');
            if ($run->calculated_at === null) {
                DB::transaction(function () use ($period, $run): void {
                    $this->projections->reconcile($period, final: true);
                    $run->update(['calculated_at' => now()]);
                });
            }
            foreach (UserPeriodActivity::where('activity_period_id', $period->id)->orderBy('id')->lazyById(200) as $activity) {
                foreach (['cashback', 'invite', 'binary'] as $type) {
                    if (BigDecimal::of($activity->{$type})->isLessThanOrEqualTo('0')) {
                        continue;
                    }
                    DB::transaction(function () use ($period, $activity, $type): void {
                        $user = User::whereKey($activity->user_id)->lockForUpdate()->firstOrFail();
                        $existing = BonusPayout::where('activity_period_id', $period->id)->where('user_id', $user->id)->where('type', $type)->first();
                        if ($existing !== null) {
                            if (BigDecimal::of($existing->amount)->compareTo($activity->{$type}) !== 0) {
                                throw new RuntimeException('An immutable payout differs from final activity.');
                            }

                            return;
                        }
                        $wallet = $type === 'cashback' ? WalletType::GiftBalance : WalletType::RegularBalance;
                        $posting = $this->wallets->post($user, $wallet, $activity->{$type}, $type.'_bonus', $period->id.':'.$user->id, ['activity_period_id' => $period->id, 'program' => $activity->program]);
                        $payout = BonusPayout::create(['activity_period_id' => $period->id, 'user_id' => $user->id, 'type' => $type, 'amount' => $activity->{$type}, 'ledger_transaction_id' => $posting->id, 'calculation' => $activity->toArray()]);
                        Notification::create(['user_id' => $user->id, 'type' => $type.'_bonus_credited', 'title' => 'Начислен бонус',
                            'message' => sprintf('%s: %s у.е.', ['cashback' => 'Кэшбэк', 'invite' => 'Инвайт', 'binary' => 'Бинар'][$type], $activity->{$type}),
                            'data' => ['payout_id' => $payout->id, 'wallet' => $wallet->value, 'url' => '/office/balance'], 'created_at' => now()]);
                    }, attempts: 3);
                }
            }
            DB::transaction(function () use ($period, $run): void {
                $totals = ['cashback' => '0.00', 'binary' => '0.00', 'invite' => '0.00'];
                foreach (BonusPayout::where('activity_period_id', $period->id)->selectRaw('type, SUM(amount) AS total')->groupBy('type')->get() as $row) {
                    $totals[$row->type] = (string) BigDecimal::of($row->total)->toScale(2);
                }
                $totals['total'] = (string) BigDecimal::of($totals['cashback'])->plus($totals['binary'])->plus($totals['invite'])->toScale(2);
                $run->update(['completed_at' => now(), 'totals' => $totals, 'last_error' => null]);
                $period->update(['status' => 'settled']);
                $this->outbox->record('settlement:'.$run->id.':completed', 'settlement_completed', ['settlement_id' => $run->id]);
            });
            $this->deliver($run, 'completed');

            return $run->fresh();
        } catch (Throwable $exception) {
            $run?->update(['last_error' => $exception->getMessage()]);
            throw $exception;
        } finally {
            DB::select("SELECT pg_advisory_unlock(hashtextextended('bonus-settlement', 0))");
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
