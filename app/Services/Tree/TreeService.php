<?php

declare(strict_types=1);

namespace App\Services\Tree;

use App\Enums\PartnerRank;
use App\Models\BinaryTreeNode;
use App\Models\UserPeriodActivity;
use App\Repositories\TreeRepository;
use App\Services\ActivityPeriodService;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

class TreeService
{
    private const DEFAULT_DEPTH = 3;

    private const MAX_DEPTH = 5;

    private const DEFAULT_SEARCH_LIMIT = 10;

    private const MAX_SEARCH_LIMIT = 50;

    private const DEFAULT_PERSONAL_PARTNERS_PER_PAGE = 20;

    private const MAX_PERSONAL_PARTNERS_PER_PAGE = 100;

    public function __construct(
        private readonly TreeRepository $repository,
    ) {}

    public function getTree(
        int $currentUserId,
        ?string $publicId = null,
        int $depth = self::DEFAULT_DEPTH,
    ): array {
        $depth = max(
            0,
            min(
                $depth,
                self::MAX_DEPTH,
            ),
        );

        $rows = $this->repository->getSubtree(
            ownerUserId: $currentUserId,
            rootPublicId: $publicId,
            maxDepth: $depth,
        );

        if ($rows === []) {
            throw (new ModelNotFoundException)
                ->setModel(
                    BinaryTreeNode::class,
                );
        }

        return $this->buildTree(
            $rows,
            $depth,
        );
    }

    public function isPlaced(
        int $userId,
    ): bool {
        return $this->repository->isPlaced(
            $userId,
        );
    }

    public function search(
        int $currentUserId,
        string $query,
        int $limit = self::DEFAULT_SEARCH_LIMIT,
    ): array {
        $query = trim($query);

        if ($query === '') {
            return [];
        }

        $limit = max(
            1,
            min(
                $limit,
                self::MAX_SEARCH_LIMIT,
            ),
        );

        $rows = $this->repository->searchDownline(
            ownerUserId: $currentUserId,
            query: $query,
            limit: $limit,
        );

        return array_map(
            static fn (object $row): array => [
                'publicId' => $row->public_id,

                'firstName' => $row->first_name,

                'lastName' => $row->last_name,
            ],
            $rows,
        );
    }

    public function getPersonalPartners(
        int $userId,
        int $page = 1,
        int $perPage = self::DEFAULT_PERSONAL_PARTNERS_PER_PAGE,
        string $query = '',
    ): array {
        $page = max(
            1,
            $page,
        );

        $perPage = max(
            1,
            min(
                $perPage,
                self::MAX_PERSONAL_PARTNERS_PER_PAGE,
            ),
        );

        $query = trim(
            $query,
        );

        $offset =
            ($page - 1)
            * $perPage;

        $result =
            $this->repository
                ->getPersonalPartners(
                    userId: $userId,

                    query: $query,

                    limit: $perPage,

                    offset: $offset,
                );

        $total =
            $result['total'];

        $totalPages =
            $total > 0
                ? (int) ceil(
                    $total
                    / $perPage,
                )
                : 0;

        $items = $result['items']
            ->map(
                static fn (
                    object $partner,
                ): array => [
                    'publicId' => $partner
                        ->public_id,

                    'firstName' => $partner
                        ->first_name,

                    'lastName' => $partner
                        ->last_name,

                    'registeredAt' => CarbonImmutable::parse(
                        $partner
                            ->created_at,
                    )->toISOString(),
                ],
            )
            ->values()
            ->all();

        return [
            'items' => $items,

            'total' => $total,

            'page' => $page,

            'perPage' => $perPage,

            'totalPages' => $totalPages,
        ];
    }

    private function buildTree(
        array $rows,
        int $maxDepth,
    ): array {
        $period = app(ActivityPeriodService::class)->at();
        $ids = array_map(fn (object $row): int => (int) $row->user_id, $rows);
        $activities = UserPeriodActivity::where('activity_period_id', $period->id)->whereIn('user_id', $ids)->get()->keyBy('user_id');
        $rankVolumes = DB::table('binary_tree_volumes')->whereIn('user_id', $ids)->get()->keyBy('user_id');
        $nodes = [];

        $rootId = null;

        foreach ($rows as $row) {
            $activity = $activities->get($row->user_id);
            $activityData = $activity?->only(['is_active', 'program', 'personal_pv', 'personal_pv_without_upgrade', 'left_pv', 'right_pv', 'left_pv_without_upgrade', 'right_pv_without_upgrade', 'expires_at', 'recalculated_at']) ?? [
                'is_active' => false, 'program' => 'A', 'personal_pv' => '0.00', 'personal_pv_without_upgrade' => '0.00', 'left_pv' => '0.00', 'right_pv' => '0.00', 'left_pv_without_upgrade' => '0.00', 'right_pv_without_upgrade' => '0.00', 'expires_at' => null, 'recalculated_at' => null];
            $matched = BigDecimal::of($activityData['left_pv'])->isLessThan($activityData['right_pv']) ? $activityData['left_pv'] : $activityData['right_pv'];
            $activityData = [...$activityData, 'matched_pv' => $matched, 'period_start' => $period->starts_at->toISOString(), 'period_end' => $period->ends_at->toISOString()];
            $rank = PartnerRank::from(
                (int) $row->rank,
            );

            $nodes[
                (int) $row->user_id
            ] = [
                'publicId' => $row->public_id,

                'firstName' => $row->first_name,

                'lastName' => $row->last_name,

                'sponsorPublicId' => $row->sponsor_public_id,

                'leftBranchPublicId' => $row->left_branch_public_id,

                'rightBranchPublicId' => $row->right_branch_public_id,

                'leftVolume' => $row->left_volume,

                'rightVolume' => $row->right_volume,

                'packageName' => null,
                'activity' => $activityData,
                'rankVolumes' => collect((array) $rankVolumes->get($row->user_id))->only(['left_volume_with_upgrade', 'right_volume_with_upgrade', 'left_volume_without_upgrade', 'right_volume_without_upgrade'])->all(),

                'registeredAt' => CarbonImmutable::parse(
                    $row->registered_at,
                )->toISOString(),

                'status' => $rank->status(),

                'isExpanded' => (int) $row->depth
                    < $maxDepth,

                'children' => [
                    [
                        'position' => 'left',
                        'node' => null,
                    ],
                    [
                        'position' => 'right',
                        'node' => null,
                    ],
                ],
            ];

            if (
                (int) $row->depth
                === 0
            ) {
                $rootId =
                    (int) $row->user_id;
            }
        }

        if ($rootId === null) {
            throw new \RuntimeException(
                'Binary tree response has no root.',
            );
        }

        /*
         * Important:
         * children are attached bottom-up.
         *
         * Otherwise PHP arrays would copy
         * incomplete child nodes.
         */
        $reversed = array_reverse(
            $rows,
        );

        foreach ($reversed as $row) {
            if (
                (int) $row->depth
                === 0
            ) {
                continue;
            }

            if (
                $row->parent_user_id
                === null
                || $row->position
                === null
            ) {
                throw new \RuntimeException(
                    sprintf(
                        'Invalid binary tree node: %s',
                        $row->user_id,
                    ),
                );
            }

            $userId =
                (int) $row->user_id;

            $parentId =
                (int) $row->parent_user_id;

            if (
                ! isset(
                    $nodes[$parentId],
                )
            ) {
                throw new \RuntimeException(
                    sprintf(
                        'Tree parent not loaded: user=%d parent=%d',
                        $userId,
                        $parentId,
                    ),
                );
            }

            $index = match (
                $row->position
            ) {
                'left' => 0,
                'right' => 1,

                default => throw new \RuntimeException(
                    sprintf(
                        'Invalid binary position: %s',
                        $row->position,
                    ),
                ),
            };

            $nodes[
                $parentId
            ]['children'][
                $index
            ]['node'] =
                $nodes[$userId];
        }

        return $nodes[$rootId];
    }
}
