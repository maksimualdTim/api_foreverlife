<?php

declare(strict_types=1);

namespace App\Services\Reports;

use App\Services\Migration\LegacyReportImporter;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Sales by program (Start, Pro, Elite) and separate products for the admin start page. The turnover is the common
 * purchasing volume of the statistics report: regular-balance orders plus legacy Forever Plus and regional fees.
 * Gift-balance orders are reported apart and never counted in it.
 */
final class SalesSummary
{
    /** Program code => stored program letter. */
    private const PROGRAMS = ['start' => 'A', 'pro' => 'B', 'elite' => 'C'];

    /**
     * @param  ?CarbonImmutable  $from  Inclusive.
     * @param  ?CarbonImmutable  $to  Exclusive.
     * @return array<string, mixed>
     */
    public function build(?CarbonImmutable $from, ?CarbonImmutable $to, ?string $market): array
    {
        $scope = function (Builder $query, string $time, string $marketColumn) use ($from, $to, $market): Builder {
            return $query->when($from !== null, fn (Builder $query) => $query->where($time, '>=', $from))
                ->when($to !== null, fn (Builder $query) => $query->where($time, '<', $to))
                ->when($market !== null, fn (Builder $query) => $query->where($marketColumn, $market));
        };
        $items = fn (): Builder => $scope(DB::table('order_items')->join('orders', 'orders.id', '=', 'order_items.order_id'), 'orders.created_at', 'orders.market');

        $packages = $items()->where('orders.wallet', 'regular_balance')->whereIn('order_items.type', ['package_purchase', 'package_upgrade'])
            ->selectRaw($this->programSql().' AS program, order_items.type, COUNT(*) AS count, SUM(order_items.line_total) AS amount')->groupByRaw('1, 2')->get();
        $sales = function (?string $program, string $type) use ($packages): array {
            $row = $packages->first(fn (object $row): bool => $row->program === $program && $row->type === $type);

            return $this->figure($row?->count, $row?->amount);
        };
        $programs = [];
        foreach ([...self::PROGRAMS, 'other' => null] as $code => $letter) {
            $purchases = $sales($letter, 'package_purchase');
            $upgrades = $sales($letter, 'package_upgrade');
            $programs[] = ['code' => $code, 'purchases' => $purchases, 'upgrades' => $upgrades, 'total' => $this->sum($purchases['amount'], $upgrades['amount'])];
        }

        $products = $items()->where('order_items.type', 'product_purchase')
            ->selectRaw('orders.wallet, COUNT(DISTINCT orders.id) AS orders, SUM(order_items.quantity) AS quantity, SUM(order_items.line_total) AS amount')->groupBy('orders.wallet')->get()->keyBy('wallet');
        $product = fn (string $wallet): array => ['orders' => (int) ($products->get($wallet)?->orders ?? 0), 'quantity' => (int) ($products->get($wallet)?->quantity ?? 0), 'amount' => $this->money($products->get($wallet)?->amount)];

        $legacy = $scope(DB::table('legacy_report_entries')->where('kind', 'turnover'), 'occurred_at', 'market')
            ->selectRaw("source = 'service_fee' AS is_fee, COUNT(*) FILTER (WHERE source <> 'fp_adjust') AS count, SUM(amount) AS amount")->groupByRaw('1')->get();
        $entries = function (bool $isFee) use ($legacy): array {
            $row = $legacy->first(fn (object $row): bool => (bool) $row->is_fee === $isFee);

            return $this->figure($row?->count, $row?->amount);
        };
        $gift = $scope(DB::table('orders')->where('wallet', 'gift_balance'), 'created_at', 'market')->selectRaw('COUNT(*) AS count, SUM(total) AS amount')->first();

        $total = fn (string $type): array => $this->figure($packages->where('type', $type)->sum('count'), $this->sum(...$packages->where('type', $type)->pluck('amount')->all()));
        $totals = ['purchases' => $total('package_purchase'), 'upgrades' => $total('package_upgrade'), 'products' => $product('regular_balance')['amount'],
            'forever_plus' => $entries(false)['amount'], 'fees' => $entries(true)['amount']];
        $totals['programs'] = $this->sum($totals['purchases']['amount'], $totals['upgrades']['amount']);
        $totals['turnover'] = $this->sum($totals['programs'], $totals['products'], $totals['forever_plus'], $totals['fees']);

        return [
            'programs' => $programs,
            'start_activations' => $this->startActivations($scope),
            'products' => ['regular' => $product('regular_balance'), 'gift' => $product('gift_balance')],
            'forever_plus' => $entries(false),
            'fees' => $entries(true),
            'gift_orders' => $this->figure($gift?->count, $gift?->amount),
            'totals' => $totals,
        ];
    }

    /**
     * Start programs activated by buying separate products, and what those products cost. The purchases are the ones
     * ProgramService::activateStartProgram counts: since the user's previous program ended, up to the activation.
     *
     * @return array{count: int, amount: string}
     */
    private function startActivations(callable $scope): array
    {
        $purchases = DB::table('order_items')->join('orders', 'orders.id', '=', 'order_items.order_id')->whereColumn('orders.user_id', 'user_programs.user_id')
            ->where('orders.wallet', 'regular_balance')->where('order_items.type', 'product_purchase')->where('order_items.pv', '>', 0)
            ->whereColumn('orders.created_at', '<=', 'user_programs.activated_at')
            ->whereRaw("orders.created_at >= COALESCE((SELECT MAX(previous.expires_at) FROM user_programs previous WHERE previous.user_id = user_programs.user_id AND previous.expires_at <= user_programs.activated_at), '-infinity')")
            ->selectRaw('SUM(order_items.line_total)');
        $activations = $scope(DB::table('user_programs')->join('users', 'users.id', '=', 'user_programs.user_id')
            ->where('user_programs.program', self::PROGRAMS['start'])->whereNull('user_programs.order_item_id'), 'user_programs.activated_at', 'users.market')
            ->select('user_programs.id')->selectSub($purchases, 'amount');
        $row = DB::query()->fromSub($activations, 'activations')->selectRaw('COUNT(*) AS count, SUM(amount) AS amount')->first();

        return $this->figure($row?->count, $row?->amount);
    }

    /** The program of a package order item; legacy items only know their legacy package. */
    private function programSql(): string
    {
        $cases = '';
        foreach (LegacyReportImporter::PACKAGE_PROGRAMS as $packageId => $package) {
            $cases .= " WHEN '".$packageId."' THEN '".$package['program']."'";
        }

        return "COALESCE(order_items.snapshot->>'program', CASE order_items.snapshot->>'legacy_package_id'".$cases.' END)';
    }

    /** @return array{count: int, amount: string} */
    private function figure(int|string|float|null $count, ?string $amount): array
    {
        return ['count' => (int) $count, 'amount' => $this->money($amount)];
    }

    private function sum(?string ...$amounts): string
    {
        return $this->money((string) array_reduce($amounts, fn (BigDecimal $sum, ?string $amount): BigDecimal => $sum->plus($amount ?? '0'), BigDecimal::zero()));
    }

    private function money(?string $amount): string
    {
        return (string) BigDecimal::of($amount ?? '0')->toScale(2, RoundingMode::HalfUp);
    }
}
