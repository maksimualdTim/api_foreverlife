<?php

declare(strict_types=1);

namespace App\Services;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Calculates the scheduled bonuses. Scheduled runs freeze these values as accruals; projections show them as expected income.
 * Every bonus is paid only to partners who have an active program at the moment of the accrual and are not banned, except
 * the unpaid Hamkor bonus imported from the legacy system, which needs no activity.
 */
final class BonusAccrualCalculator
{
    public function __construct(private readonly ProgramService $programs) {}

    /**
     * Step (binary) bonus: rate × (min(left, right) − volume already paid), from the cumulative counters.
     *
     * @param  bool  $accrual  an accrual run: locks the counters and leaves the volume credited since $at to the next run
     * @param  array<int>|null  $userIds
     * @return array<int, array{left: string, right: string, matched: string, paid: string, volume: string, program: string, rate: string, amount: string}>
     */
    public function binary(?array $userIds, DateTimeInterface $at, bool $accrual = false): array
    {
        $rows = $this->unpaidStepVolumes($userIds, $accrual ? $at : null, payableOnly: true);
        $programs = $this->programs->activeAt($rows->pluck('user_id')->map(fn ($id): int => (int) $id)->all(), $at);
        $lines = [];
        foreach ($rows as $row) {
            $program = $programs[(int) $row->user_id] ?? null;
            if ($program === null) {
                continue;
            }
            $volumes = $this->stepVolumes($row);
            $rate = ProgramService::stepRate($program->program);
            $amount = $this->percentage($volumes['volume'], $rate);
            if (BigDecimal::of($amount)->isPositive()) {
                $lines[(int) $row->user_id] = [...$volumes, 'program' => $program->program, 'rate' => $rate, 'amount' => $amount];
            }
        }

        return $lines;
    }

    /**
     * Matched step volume of partners without an active program at the accrual: it is never paid. What the stronger leg
     * has above the match stays, as it does after a payout. So does the volume credited since the accrual date when it runs late.
     *
     * @return array<int, array{left: string, right: string, matched: string, paid: string, volume: string}>
     */
    public function burnedStepVolumes(DateTimeInterface $at): array
    {
        $rows = $this->unpaidStepVolumes(null, $at, payableOnly: false);
        $programs = $this->programs->activeAt($rows->pluck('user_id')->map(fn ($id): int => (int) $id)->all(), $at);

        return $rows->reject(fn (object $row): bool => isset($programs[(int) $row->user_id]))
            ->mapWithKeys(fn (object $row): array => [(int) $row->user_id => $this->stepVolumes($row)])->all();
    }

    /**
     * Hamkor bonus (stored as "invite"): once per referral, on the referral's first order with a Pro (B) or Elite (C) package, at the sponsor's rate
     * on the package PV. Elite goes before Pro when the order has both. Paid only when the sponsor had an active program both at the moment of that purchase and on the
     * accrual date that follows it; otherwise the bonus is lost.
     *
     * @param  array<int>|null  $sponsorIds
     * @return list<array{sponsor_id: int, referral_id: int, order_item_id: int, purchased_at: string, pv: string, program: string, rate: string, amount: string}>
     */
    public function invites(?array $sponsorIds, DateTimeInterface $until): array
    {
        $until = ProgramService::utc($until);
        $rows = DB::table('order_items as item')->join('orders as o', 'o.id', '=', 'item.order_id')->join('users as u', 'u.id', '=', 'o.user_id')
            ->whereExists(fn (Builder $query) => $this->payable($query, 'u.sponsor_id'))->when($sponsorIds !== null, fn ($query) => $query->whereIn('u.sponsor_id', $sponsorIds))
            ->where('item.type', 'package_purchase')->whereRaw("item.snapshot->>'program' IN ('B', 'C')")
            ->where('o.wallet', 'regular_balance')->whereNull('o.legacy_id')->where('o.created_at', '<=', $until)
            ->whereRaw(<<<'SQL'
                item.id = (SELECT first_item.id FROM order_items AS first_item JOIN orders AS first_order ON first_order.id = first_item.order_id
                    WHERE first_order.user_id = u.id AND first_order.wallet = 'regular_balance' AND first_order.legacy_id IS NULL
                    AND first_item.type = 'package_purchase' AND first_item.snapshot->>'program' IN ('B', 'C')
                    ORDER BY first_order.id, first_item.snapshot->>'program' DESC, first_item.id LIMIT 1)
                SQL)
            // A partner who bought a package in the legacy system already earned their sponsor the Hamkor bonus.
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('orders as legacy')->whereColumn('legacy.user_id', 'u.id')->whereNotNull('legacy.legacy_id'))
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('bonus_accruals as accrual')->whereColumn('accrual.order_item_id', 'item.id')->where('accrual.type', 'invite'))
            ->orderBy('item.id')
            ->get(['u.sponsor_id', 'u.id as referral_id', 'item.id as order_item_id', 'o.created_at'])
            ->map(fn (object $row): object => (object) [...(array) $row, 'pv' => (string) DB::table('pv_events')->where('order_item_id', $row->order_item_id)->sum('amount')]);
        $lines = [];
        foreach ($rows as $row) {
            $purchasedAt = CarbonImmutable::parse((string) $row->created_at);
            $program = $this->programs->activeProgram((int) $row->sponsor_id, $purchasedAt);
            if ($program === null || $this->programs->activeProgram((int) $row->sponsor_id, $this->accrualAfter($purchasedAt)->min($until)) === null) {
                continue;
            }
            $rate = ProgramService::hamkorRate($program->program);
            $amount = $this->percentage($row->pv, $rate);
            if (BigDecimal::of($amount)->isPositive()) {
                $lines[] = ['sponsor_id' => (int) $row->sponsor_id, 'referral_id' => (int) $row->referral_id, 'order_item_id' => (int) $row->order_item_id,
                    'purchased_at' => (string) $row->created_at, 'pv' => $row->pv, 'program' => $program->program, 'rate' => $rate, 'amount' => $amount];
            }
        }

        return $lines;
    }

    /**
     * Hamkor bonus the legacy system had not paid out by the import. It was earned under the legacy rules, so the next accrual
     * pays it whether or not the partner is active, within the payout limit of the package if there is one; banned partners get
     * it after they are unbanned.
     *
     * @param  array<int>|null  $userIds
     * @return Collection<int, object{id: int, user_id: int, market: string, source: string, legacy_id: int, amount: string}>
     */
    public function legacyHamkor(?array $userIds, bool $lock = false): Collection
    {
        return DB::table('legacy_hamkor_balances')->whereNull('bonus_settlement_id')->when($userIds !== null, fn ($query) => $query->whereIn('user_id', $userIds))
            ->whereExists(fn (Builder $query) => $this->payable($query, 'legacy_hamkor_balances.user_id'))->orderBy('id')
            ->when($lock, fn ($query) => $query->lockForUpdate())->get(['id', 'user_id', 'market', 'source', 'legacy_id', 'amount']);
    }

    /**
     * What one accrual pays of the partner's step and Hamkor bonuses: together they are limited by the package, and the limit
     * goes to the amounts in the given order. The rest is never paid. Without a package there is no limit.
     *
     * @param  'A'|'B'|'C'|null  $program
     * @param  list<string>  $amounts
     * @return list<string>
     */
    public function withinPayoutLimit(?string $program, array $amounts): array
    {
        if ($program === null) {
            return $amounts;
        }
        $left = BigDecimal::of(ProgramService::payoutLimit($program));
        $paid = [];
        foreach ($amounts as $amount) {
            $part = BigDecimal::min($amount, $left);
            $left = $left->minus($part);
            $paid[] = (string) $part->toScale(2);
        }

        return $paid;
    }

    /**
     * Gift bonus (cashback): the tier rate on personal PV bought in [from, until) while the user had an active program,
     * for users whose program is still active at the end of the window (now, while the window is open).
     *
     * @param  array<int>|null  $userIds
     * @param  list<array{minimum: string|int, rate: string|int}>  $tiers
     * @return array<int, array{pv: string, rate: string, amount: string}>
     */
    public function gift(?array $userIds, DateTimeInterface $from, DateTimeInterface $until, array $tiers): array
    {
        [$from, $until] = [ProgramService::utc($from), ProgramService::utc($until)];
        $accruedAt = $until->min(ProgramService::utc(now()));
        $volumes = DB::table('pv_events as e')->where('e.occurred_at', '>=', $from)->where('e.occurred_at', '<', $until)
            ->when($userIds !== null, fn ($query) => $query->whereIn('e.user_id', $userIds))
            ->whereExists(fn ($query) => $query->selectRaw('1')->from('user_programs as p')->whereColumn('p.user_id', 'e.user_id')
                ->whereColumn('p.activated_at', '<=', 'e.occurred_at')->whereColumn('p.expires_at', '>', 'e.occurred_at'))
            ->whereExists(fn (Builder $query) => $query->selectRaw('1')->from('user_programs as current')->whereColumn('current.user_id', 'e.user_id')
                ->where('current.activated_at', '<=', $accruedAt)->where('current.expires_at', '>', $accruedAt))
            ->whereExists(fn (Builder $query) => $this->payable($query, 'e.user_id'))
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

    /**
     * @param  ?DateTimeInterface  $accruedAt  the date of an accrual run: the counters are locked and taken as they were at that moment
     * @return Collection<int, object{user_id: int|string, step_left_volume: string, step_right_volume: string, step_paid_volume: string}>
     */
    private function unpaidStepVolumes(?array $userIds, ?DateTimeInterface $accruedAt, bool $payableOnly): Collection
    {
        [$left, $right] = ['volume.step_left_volume', 'volume.step_right_volume'];
        $query = DB::table('binary_tree_volumes as volume');
        if ($accruedAt !== null) {
            $query->leftJoinSub(DB::table('step_volume_credits')->where('created_at', '>=', ProgramService::utc($accruedAt))->groupBy('user_id')
                ->selectRaw("user_id, SUM(amount) FILTER (WHERE side = 'left') AS left_volume, SUM(amount) FILTER (WHERE side = 'right') AS right_volume"), 'later', 'later.user_id', '=', 'volume.user_id')
                ->lock('for update of volume');
            [$left, $right] = ["{$left} - COALESCE(later.left_volume, 0)", "{$right} - COALESCE(later.right_volume, 0)"];
        }

        return $query->whereRaw("LEAST({$left}, {$right}) > volume.step_paid_volume")
            ->when($userIds !== null, fn ($query) => $query->whereIn('volume.user_id', $userIds))
            ->when($payableOnly, fn ($query) => $query->whereExists(fn (Builder $query) => $this->payable($query, 'volume.user_id')))->orderBy('volume.user_id')
            ->selectRaw("volume.user_id, {$left} AS step_left_volume, {$right} AS step_right_volume, volume.step_paid_volume")->get();
    }

    /** @return array{left: string, right: string, matched: string, paid: string, volume: string} */
    private function stepVolumes(object $row): array
    {
        $matched = BigDecimal::min($row->step_left_volume, $row->step_right_volume);

        return ['left' => (string) $row->step_left_volume, 'right' => (string) $row->step_right_volume, 'matched' => (string) $matched,
            'paid' => (string) $row->step_paid_volume, 'volume' => (string) $matched->minus($row->step_paid_volume)];
    }

    /** Banned and deleted users receive no bonuses. */
    private function payable(Builder $query, string $userColumn): Builder
    {
        return $query->selectRaw('1')->from('users as recipient')->whereColumn('recipient.id', $userColumn)->whereNull('recipient.banned_at')->whereNull('recipient.deleted_at');
    }

    /** The first accrual moment (00:00 Tashkent on an accrual day) at or after the given time. */
    private function accrualAfter(DateTimeInterface $at): CarbonImmutable
    {
        $local = CarbonImmutable::instance($at)->setTimezone(ActivityPeriodService::TIMEZONE);
        $day = $local->startOfDay();
        if ($day->lessThan($local)) {
            $day = $day->addDay();
        }
        while (! in_array($day->day, BonusSettlementService::STEP_DAYS, true)) {
            $day = $day->addDay();
        }

        return $day->utc();
    }
}
