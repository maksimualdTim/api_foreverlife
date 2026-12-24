<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\PartnerRank;
use App\Http\Controllers\Controller;
use App\Models\PoolBonusFund;
use App\Models\RankReward;
use App\Services\ActivityPeriodService;
use App\Services\PoolBonusCalculator;
use App\Services\Reports\StatisticsReport;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Admin reports (legacy /admin/reports/* and /admin/ranks). Legacy rows
 * imported by legacy:import-reports are listed together with new data.
 */
final class ReportController extends Controller
{
    private const PER_PAGE = 50;

    /** Report type => [legacy_report_entries.kind, bonus_payouts.type]. */
    private const BONUSES = ['invite' => ['invite', 'invite'], 'cashback' => [null, 'cashback'], 'step' => ['step', 'binary'], 'pool' => [null, 'pool']];

    public function statistics(Request $request, StatisticsReport $report): JsonResponse
    {
        $currentYear = (int) now(ActivityPeriodService::TIMEZONE)->year;
        $firstYear = min($report->firstYear(), $currentYear);
        $filters = $request->validate(['year' => ['nullable', 'integer', 'between:'.$firstYear.','.$currentYear], 'market' => ['nullable', 'in:UZ,KZ']]);
        $year = (int) ($filters['year'] ?? $currentYear);
        $market = $filters['market'] ?? null;

        return response()->json(['year' => $year, 'market' => $market, 'years' => range($currentYear, $firstYear), ...$report->build($year, $market)]);
    }

    public function packages(Request $request): JsonResponse
    {
        return $this->packageOrders($request, 'package_purchase', 'packages');
    }

    public function upgrades(Request $request): JsonResponse
    {
        return $this->packageOrders($request, 'package_upgrade', 'upgrades');
    }

    public function bonuses(Request $request, string $type): JsonResponse
    {
        $filters = $request->validate(['q' => ['nullable', 'string', 'max:100']]);
        [$kind, $payoutType] = self::BONUSES[$type];
        $payouts = DB::table('bonus_payouts')->join('users', 'users.id', '=', 'bonus_payouts.user_id')
            ->join('activity_periods', 'activity_periods.id', '=', 'bonus_payouts.activity_period_id')->where('bonus_payouts.type', $payoutType)
            ->selectRaw("'payout' AS source, bonus_payouts.id, users.public_id, users.first_name, users.last_name, users.phone, NULL::varchar AS title, bonus_payouts.amount, TRUE AS is_paid, bonus_payouts.created_at AS occurred_at, NULL::text AS counterparty, activity_periods.starts_at AS period_starts_at, activity_periods.ends_at AS period_ends_at");
        $this->search($payouts, $filters['q'] ?? null);
        $rows = $payouts;
        if ($kind !== null) {
            $legacy = DB::table('legacy_report_entries')->join('users', 'users.id', '=', 'legacy_report_entries.user_id')
                ->leftJoin('users as counterparty', 'counterparty.id', '=', 'legacy_report_entries.counterparty_user_id')->where('legacy_report_entries.kind', $kind)
                ->selectRaw("'legacy' AS source, legacy_report_entries.id, users.public_id, users.first_name, users.last_name, users.phone, legacy_report_entries.title, legacy_report_entries.amount, legacy_report_entries.is_paid, legacy_report_entries.occurred_at, NULLIF(CONCAT_WS(' ', counterparty.first_name, counterparty.last_name), '') AS counterparty, NULL::timestamptz AS period_starts_at, NULL::timestamptz AS period_ends_at");
            $this->search($legacy, $filters['q'] ?? null);
            $rows = $legacy->unionAll($payouts);
        }
        $union = DB::query()->fromSub($rows, 'bonuses');
        $page = (clone $union)->orderByDesc('occurred_at')->orderByDesc('id')->paginate(self::PER_PAGE)->withPath('/office/admin/reports/'.$type.'-bonuses')->withQueryString()
            ->through(fn (object $row): array => ['id' => $row->source.':'.$row->id, 'source' => $row->source, 'user' => $this->user($row), 'title' => $row->title,
                'counterparty' => $row->counterparty, 'amount' => $row->amount, 'is_paid' => (bool) $row->is_paid, 'occurred_at' => $this->iso($row->occurred_at),
                'period' => $row->period_starts_at === null ? null : ['starts_at' => $this->iso($row->period_starts_at), 'ends_at' => $this->iso($row->period_ends_at)]]);

        $total = BigDecimal::of((string) (clone $union)->sum('amount'));
        if ($type === 'invite') {
            // A payout that includes the Hamkor bonus carried over at the import repeats legacy entries of the same list.
            $carriedOver = DB::table('legacy_hamkor_balances')->join('users', 'users.id', '=', 'legacy_hamkor_balances.user_id')->whereNotNull('legacy_hamkor_balances.bonus_settlement_id');
            $this->search($carriedOver, $filters['q'] ?? null);
            $total = $total->minus((string) $carriedOver->sum('legacy_hamkor_balances.amount'));
        }

        return response()->json(['bonuses' => $page, 'total_amount' => $this->decimal($total), 'filters' => array_filter($filters)]);
    }

    /**
     * Pool bonus statistics by network: the expected pools of the open period and the funds frozen by past accrual runs on the 8th.
     */
    public function poolBonuses(PoolBonusCalculator $pool, ActivityPeriodService $periods): JsonResponse
    {
        $period = $periods->at();
        $projection = $pool->calculate($period);
        $tier = fn (int $rank): array => PartnerRank::from($rank)->status();
        $paid = DB::table('bonus_payouts')->where('type', 'pool')->groupBy('bonus_settlement_id')
            ->selectRaw('bonus_settlement_id, SUM(amount) AS amount, COUNT(DISTINCT user_id) AS recipients')->get()->keyBy('bonus_settlement_id');
        $runs = PoolBonusFund::with('settlement.period')->orderByDesc('bonus_settlement_id')->orderByDesc('market')->orderBy('rank')
            ->limit(24 * count(PoolBonusCalculator::TIERS) * count(PoolBonusCalculator::MARKETS))->get()
            ->groupBy('bonus_settlement_id')->map(fn ($funds, $settlementId): array => [
                'run_at' => $this->iso($funds->first()->settlement->run_at),
                'period' => ['starts_at' => $this->iso($funds->first()->settlement->period->starts_at), 'ends_at' => $this->iso($funds->first()->settlement->period->ends_at)],
                'paid' => $this->decimal($paid->get($settlementId)?->amount ?? '0'),
                'recipients' => (int) ($paid->get($settlementId)?->recipients ?? 0),
                'markets' => $funds->groupBy(fn (PoolBonusFund $fund): string => (string) $fund->market)->map(fn ($marketFunds, $market): array => [
                    'market' => $market === '' ? null : $market, 'company_pv' => $this->decimal($marketFunds->first()->company_pv),
                    'tiers' => $marketFunds->map(fn (PoolBonusFund $fund): array => [...$tier($fund->rank), 'rank' => $fund->rank, 'minimum' => $fund->minimum_branch_pv, 'rate' => $fund->rate,
                        'fund' => $fund->fund, 'participants' => $fund->participants, 'share' => $fund->share])->values()->all(),
                ])->values()->all(),
            ])->values();

        return response()->json([
            'current' => ['period' => ['starts_at' => $this->iso($period->starts_at), 'ends_at' => $this->iso($period->ends_at)],
                'markets' => array_map(fn (string $market): array => ['market' => $market, 'company_pv' => $projection['markets'][$market]['company_pv'],
                    'tiers' => array_map(fn (array $row): array => [...$tier($row['rank']), 'rank' => $row['rank'], 'minimum' => $row['minimum'], 'rate' => $row['rate'], 'fund' => $row['fund'],
                        'participants' => count($row['participants']), 'share' => $row['share']], $projection['markets'][$market]['tiers'])], PoolBonusCalculator::MARKETS)],
            'runs' => $runs,
            'total_paid' => $this->decimal(DB::table('bonus_payouts')->where('type', 'pool')->sum('amount')),
        ]);
    }

    public function ranks(Request $request): JsonResponse
    {
        $filters = $request->validate(['rank' => ['nullable', 'integer', 'between:0,9'], 'q' => ['nullable', 'string', 'max:100'], 'limit' => ['nullable', 'integer', Rule::in([20, 50, 100, 200])]]);
        $query = DB::table('users')->where('role', 'partner')->where('current_rank', '>=', 0)
            ->select(['users.public_id', 'users.first_name', 'users.last_name', 'users.phone', 'users.current_rank'])
            ->selectSub(DB::table('user_rank_history')->whereColumn('user_rank_history.user_id', 'users.id')->selectRaw('MAX(awarded_at)'), 'awarded_at');
        if (isset($filters['rank'])) {
            $query->where('current_rank', (int) $filters['rank']);
        }
        $this->search($query, $filters['q'] ?? null);
        $page = $query->orderByRaw('awarded_at DESC NULLS LAST')->orderByDesc('users.id')->paginate((int) ($filters['limit'] ?? self::PER_PAGE))
            ->withPath('/office/admin/reports/ranks')->withQueryString()
            ->through(fn (object $row): array => ['user' => $this->user($row), 'rank' => (int) $row->current_rank, 'awarded_at' => $this->iso($row->awarded_at)]);

        return response()->json(['users' => $page, 'filters' => array_filter($filters, fn ($value): bool => $value !== null)]);
    }

    public function travelers(Request $request): JsonResponse
    {
        $filters = $request->validate(['traveled' => ['nullable', 'in:all,yes,no'], 'status' => ['nullable', 'integer', 'between:2,7'], 'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'], 'q' => ['nullable', 'string', 'max:100'], 'trips_count' => ['nullable', 'integer', 'between:1,20']]);
        $trips = function () use ($filters): Builder {
            $query = DB::table('rank_rewards')->where('rank_rewards.type', RankReward::TYPE_TRAVEL);
            match ($filters['traveled'] ?? 'all') {
                'yes' => $query->where('rank_rewards.is_traveled', true),
                'no' => $query->where('rank_rewards.is_traveled', false),
                default => null,
            };
            if (isset($filters['status'])) {
                $query->where('rank_rewards.rank', (int) $filters['status']);
            }
            if (isset($filters['from'])) {
                $query->where('rank_rewards.awarded_at', '>=', CarbonImmutable::parse($filters['from'], ActivityPeriodService::TIMEZONE)->startOfDay()->utc());
            }
            if (isset($filters['to'])) {
                $query->where('rank_rewards.awarded_at', '<', CarbonImmutable::parse($filters['to'], ActivityPeriodService::TIMEZONE)->addDay()->startOfDay()->utc());
            }

            return $query;
        };
        $users = $trips()->join('users', 'users.id', '=', 'rank_rewards.user_id')->groupBy('users.id')
            ->select(['users.id', 'users.public_id', 'users.first_name', 'users.last_name', 'users.phone'])->selectRaw('MAX(rank_rewards.awarded_at) AS last_awarded_at');
        if (isset($filters['trips_count'])) {
            $users->havingRaw('COUNT(*) = ?', [(int) $filters['trips_count']]);
        }
        $this->search($users, $filters['q'] ?? null);
        $userIds = DB::query()->fromSub(clone $users, 'travelers')->select('id');
        $page = $users->orderByDesc('last_awarded_at')->orderByDesc('users.id')->paginate(self::PER_PAGE)->withPath('/office/admin/reports/travelers')->withQueryString();
        $ids = collect($page->items())->pluck('id')->all();
        $pageTrips = $trips()->whereIn('rank_rewards.user_id', $ids)->orderByDesc('rank_rewards.awarded_at')->orderBy('rank_rewards.rank')->orderBy('rank_rewards.slot')->get()->groupBy('user_id');
        $orders = DB::table('orders')->whereIn('user_id', $ids)->whereIn('type', ['package_purchase', 'package_upgrade', 'mixed_purchase'])->orderByDesc('created_at')
            ->get(['user_id', 'public_id', 'legacy_id', 'type', 'status', 'total', 'created_at'])->groupBy('user_id');
        $page->through(function (object $row) use ($pageTrips, $orders): array {
            $items = ($pageTrips->get($row->id) ?? collect())->map(fn (object $trip): array => ['id' => $trip->id, 'rank' => (int) $trip->rank, 'slot' => (int) $trip->slot, 'amount' => $trip->amount,
                'awarded_at' => $this->iso($trip->awarded_at), 'is_traveled' => (bool) $trip->is_traveled, 'traveled_at' => $this->iso($trip->traveled_at)])->values();
            $amount = fn (bool $traveled): string => $this->decimal($items->where('is_traveled', $traveled)->reduce(fn (BigDecimal $sum, array $trip): BigDecimal => $sum->plus($trip['amount']), BigDecimal::zero()));

            return ['user' => $this->user($row), 'trips' => $items,
                'summary' => ['trips_total' => $items->count(), 'trips_used' => $items->where('is_traveled', true)->count(), 'trips_left' => $items->where('is_traveled', false)->count(),
                    'amount_total' => $this->decimal(BigDecimal::of($amount(true))->plus($amount(false))), 'amount_used' => $amount(true), 'amount_left' => $amount(false)],
                'orders' => ($orders->get($row->id) ?? collect())->map(fn (object $order): array => ['public_id' => $order->public_id, 'legacy_id' => $order->legacy_id,
                    'type' => $order->type, 'status' => $order->status, 'total' => $order->total, 'created_at' => $this->iso($order->created_at)])->values()];
        });

        return response()->json(['travelers' => $page, 'total_amount' => $this->decimal($trips()->whereIn('rank_rewards.user_id', $userIds)->sum('rank_rewards.amount')),
            'filters' => array_filter($filters, fn ($value): bool => $value !== null)]);
    }

    public function markTrip(Request $request, RankReward $reward): JsonResponse
    {
        abort_unless($reward->type === RankReward::TYPE_TRAVEL, 404);
        $traveled = (bool) $request->validate(['traveled' => ['required', 'boolean']])['traveled'];
        $reward->update(['is_traveled' => $traveled, 'traveled_at' => $traveled ? now() : null]);

        return response()->json(['trip' => ['id' => $reward->id, 'is_traveled' => $reward->is_traveled, 'traveled_at' => $reward->traveled_at?->toISOString()]]);
    }

    private function packageOrders(Request $request, string $type, string $path): JsonResponse
    {
        $filters = $request->validate(['q' => ['nullable', 'string', 'max:100'], 'package' => ['nullable', 'string', 'max:255']]);
        $packageName = "COALESCE(order_items.snapshot->>'name', order_items.name)";
        $query = DB::table('order_items')->join('orders', 'orders.id', '=', 'order_items.order_id')->join('users', 'users.id', '=', 'orders.user_id')->where('order_items.type', $type);
        $packages = (clone $query)->selectRaw($packageName.' AS name')->distinct()->orderBy('name')->pluck('name');
        if (isset($filters['package'])) {
            $query->whereRaw($packageName.' = ?', [$filters['package']]);
        }
        $this->search($query, $filters['q'] ?? null);
        $total = (clone $query)->sum('order_items.line_total');
        $page = $query->select(['order_items.id', 'order_items.name', 'order_items.line_total', 'orders.public_id AS order_id', 'orders.legacy_id', 'orders.status', 'orders.wallet', 'orders.created_at',
            'users.public_id', 'users.first_name', 'users.last_name', 'users.phone'])->selectRaw($packageName.' AS package')
            ->orderByDesc('orders.created_at')->orderByDesc('order_items.id')->paginate(self::PER_PAGE)->withPath('/office/admin/reports/'.$path)->withQueryString()
            ->through(fn (object $row): array => ['id' => $row->id, 'order_id' => $row->order_id, 'legacy_id' => $row->legacy_id === null ? null : (int) $row->legacy_id,
                'package' => $row->package, 'name' => $row->name, 'amount' => $row->line_total, 'status' => $row->status, 'wallet' => $row->wallet,
                'user' => $this->user($row), 'created_at' => $this->iso($row->created_at)]);

        return response()->json(['orders' => $page, 'packages' => $packages, 'total_amount' => $this->decimal($total), 'filters' => array_filter($filters)]);
    }

    /** Name, public ID or phone, as in the other admin lists. */
    private function search(Builder $query, ?string $term): void
    {
        $term = trim((string) $term);
        if ($term === '') {
            return;
        }
        $like = '%'.$term.'%';
        $digits = preg_replace('/\D+/', '', $term);
        $query->where(function (Builder $query) use ($like, $digits): void {
            $query->where('users.public_id', 'ILIKE', $like)
                ->orWhereRaw("CONCAT_WS(' ', users.first_name, users.last_name) ILIKE ?", [$like])
                ->orWhereRaw("CONCAT_WS(' ', users.last_name, users.first_name) ILIKE ?", [$like]);
            if ($digits !== '') {
                $query->orWhereRaw("REGEXP_REPLACE(users.phone, '[^0-9]', '', 'g') LIKE ?", ['%'.$digits.'%']);
            }
        });
    }

    /** @return array{public_id: string, name: string, phone: string} */
    private function user(object $row): array
    {
        return ['public_id' => (string) $row->public_id, 'name' => trim($row->first_name.' '.$row->last_name), 'phone' => (string) $row->phone];
    }

    private function iso(mixed $value): ?string
    {
        return $value === null ? null : CarbonImmutable::parse((string) $value)->toISOString();
    }

    private function decimal(mixed $value): string
    {
        return (string) BigDecimal::of($value instanceof BigDecimal ? $value : (string) ($value ?? '0'))->toScale(2);
    }
}
