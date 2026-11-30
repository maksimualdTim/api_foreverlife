<?php

declare(strict_types=1);

namespace App\Services;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;

/**
 * Calculates the scheduled bonuses. Scheduled runs freeze these values as accruals; projections show them as expected income.
 */
final class BonusAccrualCalculator
{
    public function __construct(private readonly ProgramService $programs) {}

    /**
     * Step (binary) bonus: rate × (min(left, right) − volume already paid), from the cumulative counters.
     *
     * @param  array<int>|null  $userIds
     * @return array<int, array{left: string, right: string, matched: string, paid: string, volume: string, program: string|null, rate: string, amount: string}>
     */
    public function binary(?array $userIds, DateTimeInterface $at, bool $lock = false): array
    {
        $rows = DB::table('binary_tree_volumes')->whereRaw('LEAST(step_left_volume, step_right_volume) > step_paid_volume')
            ->when($userIds !== null, fn ($query) => $query->whereIn('user_id', $userIds))->orderBy('user_id')
            ->when($lock, fn ($query) => $query->lockForUpdate())->get(['user_id', 'step_left_volume', 'step_right_volume', 'step_paid_volume']);
        $programs = $this->programs->rateProgramsAt($rows->pluck('user_id')->map(fn ($id): int => (int) $id)->all(), $at);
        $lines = [];
        foreach ($rows as $row) {
            $left = BigDecimal::of($row->step_left_volume);
            $right = BigDecimal::of($row->step_right_volume);
            $matched = $left->isLessThan($right) ? $left : $right;
            $volume = $matched->minus($row->step_paid_volume);
            $program = $programs[(int) $row->user_id] ?? null;
            $rate = ProgramService::rate($program);
            $amount = $this->percentage((string) $volume, $rate);
            if (BigDecimal::of($amount)->isPositive()) {
                $lines[(int) $row->user_id] = ['left' => (string) $left, 'right' => (string) $right, 'matched' => (string) $matched, 'paid' => (string) $row->step_paid_volume,
                    'volume' => (string) $volume, 'program' => $program, 'rate' => $rate, 'amount' => $amount];
            }
        }

        return $lines;
    }

    /**
     * Invite bonus: once per referral, on the referral's first Pro (B) or Elite (C) package purchase, at the sponsor's rate
     * on the package PV. Paid only when the sponsor had an active program at the moment of that purchase.
     *
     * @param  array<int>|null  $sponsorIds
     * @return list<array{sponsor_id: int, referral_id: int, order_item_id: int, purchased_at: string, pv: string, program: string, rate: string, amount: string}>
     */
    public function invites(?array $sponsorIds, DateTimeInterface $until): array
    {
        $until = ProgramService::utc($until);
        $rows = DB::table('order_items as item')->join('orders as o', 'o.id', '=', 'item.order_id')->join('users as u', 'u.id', '=', 'o.user_id')
            ->whereNotNull('u.sponsor_id')->when($sponsorIds !== null, fn ($query) => $query->whereIn('u.sponsor_id', $sponsorIds))
            ->where('item.type', 'package_purchase')->whereRaw("item.snapshot->>'program' IN ('B', 'C')")
            ->where('o.wallet', 'regular_balance')->whereNull('o.legacy_id')->where('o.created_at', '<=', $until)
            ->whereRaw(<<<'SQL'
                item.id = (SELECT MIN(first_item.id) FROM order_items AS first_item JOIN orders AS first_order ON first_order.id = first_item.order_id
                    WHERE first_order.user_id = u.id AND first_order.wallet = 'regular_balance' AND first_order.legacy_id IS NULL
                    AND first_item.type = 'package_purchase' AND first_item.snapshot->>'program' IN ('B', 'C'))
                SQL)
            // A partner who bought a package in the legacy system already earned their sponsor the invite bonus.
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('orders as legacy')->whereColumn('legacy.user_id', 'u.id')->whereNotNull('legacy.legacy_id'))
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('bonus_accruals as accrual')->whereColumn('accrual.order_item_id', 'item.id')->where('accrual.type', 'invite'))
            ->orderBy('item.id')
            ->get(['u.sponsor_id', 'u.id as referral_id', 'item.id as order_item_id', 'o.created_at'])
            ->map(fn (object $row): object => (object) [...(array) $row, 'pv' => (string) DB::table('pv_events')->where('order_item_id', $row->order_item_id)->sum('amount')]);
        $lines = [];
        foreach ($rows as $row) {
            $program = $this->programs->activeProgram((int) $row->sponsor_id, new \DateTimeImmutable((string) $row->created_at));
            if ($program === null) {
                continue;
            }
            $rate = ProgramService::rate($program->program);
            $amount = $this->percentage($row->pv, $rate);
            if (BigDecimal::of($amount)->isPositive()) {
                $lines[] = ['sponsor_id' => (int) $row->sponsor_id, 'referral_id' => (int) $row->referral_id, 'order_item_id' => (int) $row->order_item_id,
                    'purchased_at' => (string) $row->created_at, 'pv' => $row->pv, 'program' => $program->program, 'rate' => $rate, 'amount' => $amount];
            }
        }

        return $lines;
    }

    /**
     * Gift bonus (cashback): the tier rate on personal PV bought in [from, until) while the user had an active program.
     *
     * @param  array<int>|null  $userIds
     * @param  list<array{minimum: string|int, rate: string|int}>  $tiers
     * @return array<int, array{pv: string, rate: string, amount: string}>
     */
    public function gift(?array $userIds, DateTimeInterface $from, DateTimeInterface $until, array $tiers): array
    {
        [$from, $until] = [ProgramService::utc($from), ProgramService::utc($until)];
        $volumes = DB::table('pv_events as e')->where('e.occurred_at', '>=', $from)->where('e.occurred_at', '<', $until)
            ->when($userIds !== null, fn ($query) => $query->whereIn('e.user_id', $userIds))
            ->whereExists(fn ($query) => $query->selectRaw('1')->from('user_programs as p')->whereColumn('p.user_id', 'e.user_id')
                ->whereColumn('p.activated_at', '<=', 'e.occurred_at')->whereColumn('p.expires_at', '>', 'e.occurred_at'))
            ->groupBy('e.user_id')->orderBy('e.user_id')->selectRaw('e.user_id, SUM(e.amount) AS pv')->pluck('pv', 'user_id');
        $lines = [];
        foreach ($volumes as $userId => $pv) {
            $rate = '0';
            foreach ($tiers as $tier) {
                if (BigDecimal::of((string) $pv)->isGreaterThanOrEqualTo((string) $tier['minimum'])) {
                    $rate = (string) $tier['rate'];
                }
            }
            $amount = $this->percentage((string) $pv, $rate);
            if (BigDecimal::of($amount)->isPositive()) {
                $lines[(int) $userId] = ['pv' => (string) $pv, 'rate' => $rate, 'amount' => $amount];
            }
        }

        return $lines;
    }

    public function percentage(string $pv, string $rate): string
    {
        return (string) BigDecimal::of($pv)->multipliedBy($rate)->dividedBy('100', 2, RoundingMode::HalfUp);
    }
}
