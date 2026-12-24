<?php

declare(strict_types=1);

namespace App\Services\Reports;

use App\Services\ActivityPeriodService;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * «Общая статистика»: the legacy monthly statistics table, by calendar month
 * in the office time zone. Legacy rows imported by legacy:import-reports and
 * new data are counted together.
 */
final class StatisticsReport
{
    /** Islambek's share of the common purchasing volume. */
    private const ISLAMBEK_RATE = '0.05';

    /** Shohida's share of the common purchasing volume. */
    private const SHOHIDA_RATE = '0.015';

    public const MONEY_COLUMNS = ['travels', 'auto', 'islambek', 'shohida', 'step', 'invite', 'cashback', 'pool', 'packages', 'upgrades', 'turnover', 'cards'];

    /**
     * @return array{months: list<array<string, int|string>>, totals: array<string, int|string>}
     */
    public function build(int $year, ?string $market): array
    {
        $from = CarbonImmutable::create($year, 1, 1, 0, 0, 0, ActivityPeriodService::TIMEZONE)->utc();
        $to = $from->setTimezone(ActivityPeriodService::TIMEZONE)->addYear()->utc();
        $month = "EXTRACT(MONTH FROM %s AT TIME ZONE '".ActivityPeriodService::TIMEZONE."')::int";
        $range = fn (Builder $query, string $column): Builder => $query->where($column, '>=', $from)->where($column, '<', $to);
        $byMonth = function (Builder $query, string $time, string $value) use ($month): array {
            return $query->selectRaw(sprintf($month, $time).' AS month, '.$value.' AS value')->groupByRaw('1')->pluck('value', 'month')->all();
        };
        $marketOf = function (Builder $query, string $column) use ($market): Builder {
            return $market === null ? $query : $query->where($column, $market);
        };
        $legacy = fn (string $kind): array => $byMonth($marketOf($range(DB::table('legacy_report_entries')->where('kind', $kind), 'occurred_at'), 'market'), 'occurred_at', 'SUM(amount)');
        $payouts = fn (string $type): array => $byMonth($marketOf($range(DB::table('bonus_payouts')->join('activity_periods', 'activity_periods.id', '=', 'bonus_payouts.activity_period_id')
            ->join('users', 'users.id', '=', 'bonus_payouts.user_id')->where('bonus_payouts.type', $type), 'activity_periods.starts_at'), 'users.market'), 'activity_periods.starts_at', 'SUM(bonus_payouts.amount)');
        $rewards = fn (string $type): array => $byMonth($marketOf($range(DB::table('rank_rewards')->join('users', 'users.id', '=', 'rank_rewards.user_id')
            ->where('rank_rewards.type', $type), 'rank_rewards.awarded_at'), 'users.market'), 'rank_rewards.awarded_at', 'SUM(rank_rewards.amount)');
        $packages = fn (string $type): array => $byMonth($marketOf($range(DB::table('order_items')->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.wallet', 'regular_balance')->where('order_items.type', $type), 'orders.created_at'), 'orders.market'), 'orders.created_at', 'SUM(order_items.line_total)');

        $series = [
            'users' => $byMonth($marketOf($range(DB::table('users')->where('role', 'partner'), 'created_at'), 'market'), 'created_at', 'COUNT(*)'),
            'travels' => $rewards('travel'),
            'auto' => $rewards('auto'),
            'step' => $this->sum($legacy('step'), $payouts('binary')),
            // A payout that includes the Hamkor bonus carried over at the import repeats legacy entries counted already.
            'invite' => $this->sum($legacy('invite'), $payouts('invite'), $byMonth($marketOf($range(DB::table('legacy_hamkor_balances')
                ->join('bonus_settlements', 'bonus_settlements.id', '=', 'legacy_hamkor_balances.bonus_settlement_id')->join('activity_periods', 'activity_periods.id', '=', 'bonus_settlements.activity_period_id'),
                'activity_periods.starts_at'), 'legacy_hamkor_balances.market'), 'activity_periods.starts_at', '-SUM(legacy_hamkor_balances.amount)')),
            'cashback' => $payouts('cashback'),
            'pool' => $payouts('pool'),
            'packages' => $packages('package_purchase'),
            'upgrades' => $packages('package_upgrade'),
            // Common purchasing volume: every order paid from the regular balance, plus legacy Forever+ and regional fees.
            'turnover' => $this->sum($byMonth($marketOf($range(DB::table('orders')->where('wallet', 'regular_balance'), 'created_at'), 'market'), 'created_at', 'SUM(total)'), $legacy('turnover')),
            'cards' => $this->sum($byMonth($marketOf($range(DB::table('payme_orders')->join('users', 'users.id', '=', 'payme_orders.user_id')
                ->where('payme_orders.status', 'paid'), 'payme_orders.paid_at'), 'users.market'), 'payme_orders.paid_at', 'SUM(payme_orders.amount_usd)'), $legacy('card_topup')),
        ];

        $months = [];
        $totals = ['users' => 0, ...array_fill_keys(self::MONEY_COLUMNS, '0.00')];
        for ($number = 1; $number <= 12; $number++) {
            $turnover = $this->money($series['turnover'][$number] ?? '0');
            $row = ['month' => $number, 'users' => (int) ($series['users'][$number] ?? 0)];
            foreach (self::MONEY_COLUMNS as $column) {
                $row[$column] = match ($column) {
                    'islambek' => $this->money(BigDecimal::of($turnover)->multipliedBy(self::ISLAMBEK_RATE)),
                    'shohida' => $this->money(BigDecimal::of($turnover)->multipliedBy(self::SHOHIDA_RATE)),
                    default => $this->money($series[$column][$number] ?? '0'),
                };
                $totals[$column] = $this->money(BigDecimal::of($totals[$column])->plus($row[$column]));
            }
            $totals['users'] += $row['users'];
            $months[] = $row;
        }

        return ['months' => $months, 'totals' => $totals];
    }

    /** First year with data, for the year filter. */
    public function firstYear(): int
    {
        $first = DB::table('orders')->min('created_at') ?? DB::table('users')->min('created_at');

        return $first === null ? (int) now(ActivityPeriodService::TIMEZONE)->year : (int) CarbonImmutable::parse($first)->setTimezone(ActivityPeriodService::TIMEZONE)->year;
    }

    /**
     * @param  array<int, string>  ...$series
     * @return array<int, string>
     */
    private function sum(array ...$series): array
    {
        $result = [];
        foreach ($series as $values) {
            foreach ($values as $month => $value) {
                $result[$month] = (string) BigDecimal::of($result[$month] ?? '0')->plus((string) $value);
            }
        }

        return $result;
    }

    private function money(BigDecimal|string $value): string
    {
        return (string) BigDecimal::of((string) $value)->toScale(2, RoundingMode::HalfUp);
    }
}
