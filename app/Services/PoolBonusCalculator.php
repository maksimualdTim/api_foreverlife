<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\PartnerRank;
use App\Models\ActivityPeriod;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Pool bonus over the linear (sponsorship) tree. A branch is one personal partner with their whole team; its PV is the
 * period PV of every active member, so an inactive partner's active team still counts for the branch. A partner of a
 * tier's status or higher joins that tier's pool when their three largest branches each reach the tier's volume, their
 * program is active at the accrual and they are not banned. The Uzbekistan and Kazakhstan networks have separate pools:
 * each is the tier rate of its network's active partners' PV for the 8th-to-7th period, split equally among its participants.
 */
final class PoolBonusCalculator
{
    /** Networks with their own pools. */
    public const MARKETS = ['UZ', 'KZ'];

    /** Branches that must reach the tier volume. */
    public const BRANCHES = 3;

    /** @var array<int, array{minimum: string, rate: string}> Tier status => minimum PV of each of the largest branches and the pool rate (%). */
    public const TIERS = [
        3 => ['minimum' => '700', 'rate' => '2'],
        4 => ['minimum' => '1200', 'rate' => '1'],
        5 => ['minimum' => '2500', 'rate' => '1'],
        6 => ['minimum' => '5000', 'rate' => '1'],
        7 => ['minimum' => '15000', 'rate' => '1'],
        9 => ['minimum' => '30000', 'rate' => '1'],
    ];

    /**
     * Team PV of every user in the given sponsorship rows: their own PV when active plus the team PV of their personal partners.
     *
     * @param  iterable<object{user_id: int|string, sponsor_id: int|string|null, pv: string|null}>  $rows  pv is the period PV of an active user, null otherwise
     * @return array{volumes: array<int, string>, children: array<int, list<int>>}
     */
    public function teamVolumes(iterable $rows): array
    {
        $own = [];
        $parents = [];
        foreach ($rows as $row) {
            $id = (int) $row->user_id;
            $own[$id] = BigDecimal::of($row->pv ?? '0');
            $parents[$id] = $row->sponsor_id === null ? null : (int) $row->sponsor_id;
        }
        $children = [];
        $roots = [];
        foreach ($parents as $id => $parent) {
            if ($parent !== null && $parent !== $id && isset($own[$parent])) {
                $children[$parent][] = $id;
            } else {
                $roots[] = $id;
            }
        }
        // Breadth-first from the roots, then fold each team into its sponsor from the deepest level up; cycles are never reached.
        $order = $roots;
        for ($index = 0; $index < count($order); $index++) {
            foreach ($children[$order[$index]] ?? [] as $child) {
                $order[] = $child;
            }
        }
        $volumes = $own;
        for ($index = count($order) - 1; $index >= 0; $index--) {
            $id = $order[$index];
            $parent = $parents[$id];
            if ($parent !== null && $parent !== $id && isset($own[$parent])) {
                $volumes[$parent] = $volumes[$parent]->plus($volumes[$id]);
            }
        }

        return ['volumes' => array_map(fn (BigDecimal $volume): string => (string) $volume->toScale(2), $volumes), 'children' => $children];
    }

    /**
     * The tiers a partner of the given status takes part in with these branch volumes.
     *
     * @param  list<string>  $branchVolumes
     * @return list<int>
     */
    public function qualifiedTiers(PartnerRank $rank, array $branchVolumes): array
    {
        $largest = $this->largestBranches($branchVolumes);
        if (count($largest) < self::BRANCHES) {
            return [];
        }
        $smallest = BigDecimal::of($largest[self::BRANCHES - 1]);
        $tiers = [];
        foreach (self::TIERS as $tier => $rule) {
            if ($rank->value >= $tier && $smallest->isGreaterThanOrEqualTo($rule['minimum'])) {
                $tiers[] = $tier;
            }
        }

        return $tiers;
    }

    /**
     * @param  list<string>  $branchVolumes
     * @return list<string> the largest branch volumes, largest first
     */
    public function largestBranches(array $branchVolumes): array
    {
        usort($branchVolumes, fn (string $left, string $right): int => BigDecimal::of($right)->compareTo($left));

        return array_slice($branchVolumes, 0, self::BRANCHES);
    }

    /**
     * Sponsorship rows of the whole network with the period PV of active users.
     *
     * @return list<object{user_id: int, sponsor_id: int|null, market: string, pv: string|null}>
     */
    public function networkRows(ActivityPeriod $period): array
    {
        return DB::table('users as u')
            ->leftJoin('user_period_activities as a', fn ($join) => $join->on('a.user_id', '=', 'u.id')->where('a.activity_period_id', $period->id)->where('a.is_active', true))
            ->orderBy('u.id')->get(['u.id as user_id', 'u.sponsor_id', 'u.market', 'a.personal_pv as pv'])->all();
    }

    /**
     * The base of each network's pools: the period PV of its active partners.
     *
     * @param  iterable<object{market: string, pv: string|null}>  $rows
     * @return array<string, string>
     */
    public function companyPv(iterable $rows): array
    {
        $totals = array_fill_keys(self::MARKETS, BigDecimal::zero());
        foreach ($rows as $row) {
            if ($row->pv !== null && isset($totals[$row->market])) {
                $totals[$row->market] = $totals[$row->market]->plus($row->pv);
            }
        }

        return array_map(fn (BigDecimal $total): string => (string) $total->toScale(2), $totals);
    }

    /**
     * Pools of the period and their participants, by network.
     *
     * @return array{markets: array<string, array{company_pv: string, tiers: list<array{rank: int, minimum: string, rate: string, fund: string, share: string, participants: list<int>}>}>,
     *     partners: array<int, array{rank: int, branches: list<array{public_id: string|null, user_id: int, pv: string}>, tiers: list<int>}>}
     */
    public function calculate(ActivityPeriod $period): array
    {
        $rows = $this->networkRows($period);
        ['volumes' => $volumes, 'children' => $children] = $this->teamVolumes($rows);
        $minimum = min(array_keys(self::TIERS));
        $accruedAt = ProgramService::utc($period->ends_at)->min(ProgramService::utc(now()));
        $candidates = DB::table('users as u')
            ->whereExists(fn (Builder $query) => $query->selectRaw('1')->from('user_programs as p')->whereColumn('p.user_id', 'u.id')
                ->where('p.activated_at', '<=', $accruedAt)->where('p.expires_at', '>', $accruedAt))
            ->where('u.role', 'partner')->whereNull('u.deleted_at')->whereNull('u.banned_at')->where('u.current_rank', '>=', $minimum)
            ->orderBy('u.id')->get(['u.id', 'u.current_rank', 'u.market']);
        $partners = [];
        $participants = array_fill_keys(self::MARKETS, array_fill_keys(array_keys(self::TIERS), []));
        foreach ($candidates as $candidate) {
            $userId = (int) $candidate->id;
            $rank = PartnerRank::tryFrom((int) $candidate->current_rank) ?? PartnerRank::None;
            $branchIds = $children[$userId] ?? [];
            $branchVolumes = array_map(fn (int $id): string => $volumes[$id], $branchIds);
            $tiers = $this->qualifiedTiers($rank, $branchVolumes);
            if ($tiers === []) {
                continue;
            }
            $branches = array_map(fn (int $id): array => ['user_id' => $id, 'pv' => $volumes[$id]], $branchIds);
            usort($branches, fn (array $left, array $right): int => BigDecimal::of($right['pv'])->compareTo($left['pv']) ?: $left['user_id'] <=> $right['user_id']);
            $partners[$userId] = ['rank' => $rank->value, 'branches' => array_slice($branches, 0, self::BRANCHES), 'tiers' => $tiers];
            foreach ($tiers as $tier) {
                $participants[$candidate->market][$tier][] = $userId;
            }
        }
        $publicIds = DB::table('users')->whereIn('id', array_merge([], ...array_map(fn (array $partner): array => array_column($partner['branches'], 'user_id'), array_values($partners))))->pluck('public_id', 'id');
        foreach ($partners as &$partner) {
            $partner['branches'] = array_map(fn (array $branch): array => ['public_id' => $publicIds[$branch['user_id']] ?? null, ...$branch], $partner['branches']);
        }
        unset($partner);
        $markets = [];
        foreach ($this->companyPv($rows) as $market => $companyPv) {
            $markets[$market] = ['company_pv' => $companyPv, 'tiers' => $this->funds($companyPv, $participants[$market])];
        }

        return ['markets' => $markets, 'partners' => $partners];
    }

    /**
     * What every participant receives from all of their tiers together.
     *
     * @param  array<string, array{tiers: list<array{share: string, participants: list<int>}>}>  $markets  the networks from calculate()
     * @return array<int, string>
     */
    public function shares(array $markets): array
    {
        $shares = [];
        foreach ($markets as ['tiers' => $tiers]) {
            foreach ($tiers as $tier) {
                foreach ($tier['participants'] as $userId) {
                    $shares[$userId] = (string) BigDecimal::of($shares[$userId] ?? '0.00')->plus($tier['share']);
                }
            }
        }

        return $shares;
    }

    /**
     * @param  array<int, list<int>>  $participants
     * @return list<array{rank: int, minimum: string, rate: string, fund: string, share: string, participants: list<int>}>
     */
    private function funds(string $companyPv, array $participants): array
    {
        $funds = [];
        foreach (self::TIERS as $tier => $rule) {
            $fund = BigDecimal::of($companyPv)->multipliedBy($rule['rate'])->dividedBy('100', 2, RoundingMode::HalfUp);
            $count = count($participants[$tier]);
            // Shares are rounded down so the paid total never exceeds the fund.
            $share = $count === 0 ? BigDecimal::zero()->toScale(2) : $fund->dividedBy($count, 2, RoundingMode::Down);
            $funds[] = ['rank' => $tier, 'minimum' => (string) BigDecimal::of($rule['minimum'])->toScale(2), 'rate' => (string) BigDecimal::of($rule['rate'])->toScale(2),
                'fund' => (string) $fund, 'share' => (string) $share, 'participants' => $participants[$tier]];
        }

        return $funds;
    }
}
