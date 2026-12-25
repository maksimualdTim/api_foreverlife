<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ActivityPeriod;
use App\Models\BonusPayout;
use App\Models\User;
use App\Models\UserPeriodActivity;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class DashboardService
{
    public function __construct(private readonly ShoppingRegion $regions, private readonly ProgramService $programs, private readonly BonusAccrualCalculator $calculator) {}

    private const BONUS_TYPES = ['cashback', 'invite', 'binary', 'pool'];

    private const PAST_PERIODS_LIMIT = 36;

    /**
     * Expected payouts: the current period's projection (refreshed by polling) or, read-only, a past period —
     * actual payouts once settled, otherwise that period's projection.
     */
    public function overview(Request $request, ActivityPeriodService $periods, OutboxService $outbox): array
    {
        $user = $request->user();
        $current = $periods->at();
        $period = $this->selectedPeriod($request, $current);
        $isCurrent = $period->is($current);
        $activity = UserPeriodActivity::where('user_id', $user->id)->where('activity_period_id', $period->id)->first();
        if ($isCurrent && $user->isPartner() && $activity === null) {
            DB::transaction(fn () => $outbox->record('projection:dashboard:'.$period->id.':'.$user->id, 'recalculate', ['period_id' => $period->id, 'user_id' => $user->id]));
        }

        $bonuses = $this->bonuses($user, $period, $activity, $isCurrent);
        $total = BigDecimal::of($bonuses['cashback'])->plus($bonuses['invite'])->plus($bonuses['binary'])->plus($bonuses['pool']);
        $region = $this->regions->present($request);
        $leftPv = BigDecimal::of($activity?->left_pv ?? '0');
        $rightPv = BigDecimal::of($activity?->right_pv ?? '0');

        return [
            'period' => $this->periodPayload($period),
            'periods' => $this->periodOptions($user, $current, $period),
            'isCurrent' => $isCurrent,
            'activity' => $activity,
            'bonuses' => $bonuses,
            'total' => (string) $total->toScale(2),
            'localTotal' => (string) $total->multipliedBy($region['rate'])->toScale(0, RoundingMode::HalfUp),
            // The Start program needs all of its PV in one order, so earlier purchases do not lower it.
            'remainingPv' => (string) BigDecimal::of($this->programs->activeProgram($user->id, now()) === null ? ProgramService::START_PROGRAM_PV : '0')->toScale(2),
            'matchedPv' => (string) ($leftPv->isLessThan($rightPv) ? $leftPv : $rightPv)->toScale(2),
            'rankVolumes' => DB::table('binary_tree_volumes')->where('user_id', $user->id)->first(),
            'wallets' => ['regular_balance' => $user->balance, 'gift_balance' => $user->gift_balance],
            'rank' => (int) $user->current_rank,
        ];
    }

    /** An existing, already started period from `?period=`; anything else means the current one. */
    private function selectedPeriod(Request $request, ActivityPeriod $current): ActivityPeriod
    {
        $requested = $request->query('period');
        if (! is_string($requested) || preg_match('/^[1-9]\d{0,17}$/', $requested) !== 1) {
            return $current;
        }
        $period = ActivityPeriod::find((int) $requested);

        return $period !== null && $period->starts_at->lessThanOrEqualTo($current->starts_at) ? $period : $current;
    }

    /**
     * The current period followed by past periods in which the user has activity or payouts.
     *
     * @return list<array{id: int, starts_at: string, ends_at: string, status: string, year: int, month: int}>
     */
    private function periodOptions(User $user, ActivityPeriod $current, ActivityPeriod $selected): array
    {
        $belongsToUser = fn (string $table) => fn (Builder $query) => $query->selectRaw('1')->from($table)
            ->whereColumn($table.'.activity_period_id', 'activity_periods.id')->where($table.'.user_id', $user->id);
        $past = ActivityPeriod::where('starts_at', '<', $current->starts_at)
            ->where(fn ($query) => $query->whereExists($belongsToUser('user_period_activities'))->orWhereExists($belongsToUser('bonus_payouts')))
            ->orderByDesc('starts_at')->limit(self::PAST_PERIODS_LIMIT)->get();
        if (! $selected->is($current) && ! $past->contains($selected)) {
            $past = $past->push($selected)->sortByDesc('starts_at')->values();
        }

        return $past->prepend($current)->map(fn (ActivityPeriod $period) => $this->periodPayload($period))->all();
    }

    /** @return array{id: int, starts_at: string, ends_at: string, status: string, year: int, month: int} */
    private function periodPayload(ActivityPeriod $period): array
    {
        $start = $period->starts_at->setTimezone(ActivityPeriodService::TIMEZONE);

        return ['id' => $period->id, 'starts_at' => $period->starts_at->toISOString(), 'ends_at' => $period->ends_at->toISOString(),
            'status' => $period->status, 'year' => $start->year, 'month' => $start->month];
    }

    /**
     * Past periods show what was actually paid in them (several scheduled runs per period); the current period shows
     * the bonuses still expected. A partner without an active program receives only the Hamkor bonus carried over at the import.
     *
     * @return array{cashback: string, invite: string, binary: string, pool: string, source: 'payouts'|'projection'}
     */
    private function bonuses(User $user, ActivityPeriod $period, ?UserPeriodActivity $activity, bool $isCurrent): array
    {
        if ($isCurrent && $this->programs->activeProgram($user->id, now()) === null) {
            $hamkor = $this->calculator->legacyHamkor([$user->id])->reduce(fn (BigDecimal $sum, object $balance): BigDecimal => $sum->plus($balance->amount), BigDecimal::zero());

            return [...array_fill_keys(self::BONUS_TYPES, '0.00'), 'invite' => (string) $hamkor->toScale(2), 'source' => 'projection'];
        }
        if (! $isCurrent) {
            $payouts = BonusPayout::where('activity_period_id', $period->id)->where('user_id', $user->id)
                ->whereIn('type', self::BONUS_TYPES)->groupBy('type')->selectRaw('type, SUM(amount) AS amount')->pluck('amount', 'type');
            if ($payouts->isNotEmpty()) {
                return [...array_map(fn (string $type) => (string) BigDecimal::of($payouts[$type] ?? '0')->toScale(2), array_combine(self::BONUS_TYPES, self::BONUS_TYPES)), 'source' => 'payouts'];
            }
        }

        return [...array_map(fn (string $type) => (string) ($activity?->{$type} ?? '0.00'), array_combine(self::BONUS_TYPES, self::BONUS_TYPES)), 'source' => 'projection'];
    }
}
