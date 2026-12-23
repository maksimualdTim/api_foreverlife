<?php

declare(strict_types=1);

namespace App\Services\Tree;

use App\Enums\PartnerRank;
use App\Models\User;
use App\Repositories\TreeRepository;
use App\Services\ActivityPeriodService;
use App\Services\PoolBonusCalculator;
use App\Services\ProgramService;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * The linear tree: personal partners on the first level, their personal partners on the second and so on. Levels load
 * a few at a time; every node carries the period PV of its whole team, counted from active members only.
 */
final class LinearTreeService
{
    public const DEFAULT_DEPTH = 3;

    public const MAX_DEPTH = 5;

    /** Whole levels are added while the response stays under this many nodes; the first level is always shown. */
    private const MAX_NODES = 400;

    public function __construct(private readonly TreeRepository $repository, private readonly ActivityPeriodService $periods, private readonly PoolBonusCalculator $pool, private readonly ProgramService $programs) {}

    /**
     * @return array{tree: array<string, mixed>, pool: array<string, mixed>}
     */
    public function getTree(User $viewer, ?string $publicId = null, int $depth = self::DEFAULT_DEPTH): array
    {
        $depth = max(1, min($depth, self::MAX_DEPTH));
        $root = $publicId === null || $publicId === $viewer->public_id ? $viewer : User::where('public_id', $publicId)->first();
        if ($root === null || ! $this->repository->isInLinearDownline($viewer->id, $root->id)) {
            throw (new ModelNotFoundException)->setModel(User::class);
        }
        $period = $this->periods->at();
        $rows = $this->repository->linearDownline($root->id, $period->id);
        ['volumes' => $volumes, 'children' => $children] = $this->pool->teamVolumes($rows);
        $levels = [];
        foreach ($rows as $row) {
            $levels[(int) $row->depth][] = (int) $row->user_id;
        }
        $shownDepth = 1;
        $count = 1 + count($levels[1] ?? []);
        while ($shownDepth < $depth && isset($levels[$shownDepth + 1]) && $count + count($levels[$shownDepth + 1]) <= self::MAX_NODES) {
            $shownDepth++;
            $count += count($levels[$shownDepth]);
        }
        $own = [];
        foreach ($rows as $row) {
            $own[(int) $row->user_id] = $row->pv;
        }
        $shown = array_merge([], ...array_map(fn (int $level): array => $levels[$level] ?? [], range(0, $shownDepth)));
        $users = DB::table('users')->whereIn('id', $shown)->whereNull('deleted_at')->get(['id', 'public_id', 'first_name', 'last_name', 'current_rank'])->keyBy('id');
        $build = function (int $id, int $level) use (&$build, $users, $volumes, $children, $own, $shownDepth): ?array {
            $user = $users->get($id);
            if ($user === null) {
                return null;
            }
            $partnerIds = $children[$id] ?? [];
            $nodes = [];
            if ($level < $shownDepth) {
                $nodes = array_values(array_filter(array_map(fn (int $child): ?array => $build($child, $level + 1), $partnerIds)));
                usort($nodes, fn (array $left, array $right): int => BigDecimal::of($right['teamPv'])->compareTo($left['teamPv']) ?: strcmp($left['publicId'], $right['publicId']));
            }

            return ['publicId' => $user->public_id, 'firstName' => $user->first_name, 'lastName' => $user->last_name,
                'status' => (PartnerRank::tryFrom((int) ($user->current_rank ?? -1)) ?? PartnerRank::None)->status(),
                'isActive' => $own[$id] !== null, 'personalPv' => (string) BigDecimal::of($own[$id] ?? '0')->toScale(2), 'teamPv' => $volumes[$id],
                'partnersCount' => count($partnerIds), 'level' => $level, 'isExpanded' => $level < $shownDepth || $partnerIds === [], 'children' => $nodes];
        };
        $tree = $build($root->id, 0);
        if ($tree === null) {
            throw (new ModelNotFoundException)->setModel(User::class);
        }
        $rank = PartnerRank::tryFrom((int) ($root->current_rank ?? -1)) ?? PartnerRank::None;
        $branchVolumes = array_map(fn (int $id): string => $volumes[$id], $children[$root->id] ?? []);
        $largest = $this->pool->largestBranches($branchVolumes);
        // The pool is paid to partners whose program is still active on the accrual date, not to everyone active in the period.
        $isActive = $this->programs->activeProgram($root->id, now()) !== null;
        $qualified = $isActive ? $this->pool->qualifiedTiers($rank, $branchVolumes) : [];
        $tiers = [];
        foreach (PoolBonusCalculator::TIERS as $tierRank => $rule) {
            $tierStatus = PartnerRank::from($tierRank);
            $tiers[] = [...$tierStatus->status(), 'rank' => $tierRank, 'minimum' => (string) BigDecimal::of($rule['minimum'])->toScale(2), 'rate' => (string) BigDecimal::of($rule['rate'])->toScale(2),
                'statusReached' => $rank->value >= $tierRank,
                'branchesReached' => count(array_filter($largest, fn (string $volume): bool => BigDecimal::of($volume)->isGreaterThanOrEqualTo($rule['minimum']))),
                'qualified' => in_array($tierRank, $qualified, true)];
        }

        return ['tree' => $tree, 'pool' => ['periodStart' => $period->starts_at->toISOString(), 'periodEnd' => $period->ends_at->toISOString(), 'isActive' => $isActive,
            'status' => $rank->status(), 'branchesRequired' => PoolBonusCalculator::BRANCHES, 'largestBranches' => $largest, 'tiers' => $tiers]];
    }
}
