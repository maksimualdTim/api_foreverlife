<?php

declare(strict_types=1);

namespace App\Repositories;

use Illuminate\Support\Facades\DB;

class TreeRepository
{
    /** @param array<int> $purchaserIds
     * @return array<object>
     */
    public function ancestorsOf(array $purchaserIds): array
    {
        if ($purchaserIds === []) {
            return [];
        }
        $ids = implode(',', array_map('intval', $purchaserIds));

        return DB::select(<<<SQL
            WITH RECURSIVE ancestors AS (
                SELECT user_id AS purchaser_id, parent_user_id AS ancestor_id, position AS side,
                       ARRAY[user_id, parent_user_id] AS path, 1 AS depth
                FROM binary_tree_nodes WHERE user_id IN ({$ids}) AND parent_user_id IS NOT NULL
                UNION ALL
                SELECT a.purchaser_id, n.parent_user_id, n.position, a.path || n.parent_user_id, a.depth + 1
                FROM ancestors a JOIN binary_tree_nodes n ON n.user_id = a.ancestor_id
                WHERE n.parent_user_id IS NOT NULL AND NOT n.parent_user_id = ANY(a.path)
            ) SELECT purchaser_id, ancestor_id, side FROM ancestors ORDER BY depth, purchaser_id
            SQL);
    }

    /**
     * Everyone above these users in the binary tree, each once. The pairs of ancestorsOf() for the whole network take hundreds of megabytes.
     *
     * @param  array<int>  $userIds
     * @return list<int>
     */
    public function ancestorIdsOf(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }
        $ids = implode(',', array_map('intval', $userIds));

        return array_map(fn (object $row): int => (int) $row->user_id, DB::select(<<<SQL
            WITH RECURSIVE ancestors AS (
                SELECT parent_user_id AS user_id FROM binary_tree_nodes WHERE user_id IN ({$ids}) AND parent_user_id IS NOT NULL
                UNION
                SELECT n.parent_user_id FROM ancestors a JOIN binary_tree_nodes n ON n.user_id = a.user_id WHERE n.parent_user_id IS NOT NULL
            ) SELECT user_id FROM ancestors
            SQL));
    }

    /**
     * The user and everyone below them in the binary tree.
     *
     * @return list<int>
     */
    public function branchOf(int $userId): array
    {
        return array_map(fn (object $row): int => (int) $row->user_id, DB::select(<<<'SQL'
            WITH RECURSIVE branch AS (
                SELECT user_id FROM binary_tree_nodes WHERE user_id = ?
                UNION
                SELECT n.user_id FROM binary_tree_nodes n JOIN branch b ON n.parent_user_id = b.user_id
            ) SELECT user_id FROM branch
            SQL, [$userId]));
    }

    public function getSubtree(
        int $ownerUserId,
        ?string $rootPublicId,
        int $maxDepth,
    ): array {
        return DB::select(
            <<<'SQL'
            WITH RECURSIVE
            params AS (
                SELECT
                    CAST(? AS BIGINT) AS owner_user_id,
                    CAST(? AS TEXT) AS root_public_id,
                    CAST(? AS INTEGER) AS max_depth
            ),

            accessible AS (
                SELECT
                    btn.user_id,
                    btn.parent_user_id
                FROM binary_tree_nodes btn
                WHERE btn.user_id = (
                    SELECT owner_user_id
                    FROM params
                )

                UNION ALL

                SELECT
                    child.user_id,
                    child.parent_user_id
                FROM binary_tree_nodes child
                INNER JOIN accessible parent
                    ON child.parent_user_id = parent.user_id
            ),

            selected_root AS (
                SELECT a.user_id
                FROM accessible a

                INNER JOIN users u
                    ON u.id = a.user_id

                WHERE
                    (
                        (
                            SELECT root_public_id
                            FROM params
                        ) IS NULL

                        AND a.user_id = (
                            SELECT owner_user_id
                            FROM params
                        )
                    )

                    OR

                    (
                        (
                            SELECT root_public_id
                            FROM params
                        ) IS NOT NULL

                        AND u.public_id = (
                            SELECT root_public_id
                            FROM params
                        )
                    )

                LIMIT 1
            ),

            tree AS (
                SELECT
                    btn.user_id,
                    btn.parent_user_id,
                    btn.position,
                    0 AS depth

                FROM binary_tree_nodes btn

                INNER JOIN selected_root root
                    ON root.user_id = btn.user_id

                UNION ALL

                SELECT
                    child.user_id,
                    child.parent_user_id,
                    child.position,
                    tree.depth + 1

                FROM binary_tree_nodes child

                INNER JOIN tree
                    ON child.parent_user_id = tree.user_id

                WHERE tree.depth < (
                    SELECT max_depth
                    FROM params
                )
            )

            SELECT
                tree.user_id,
                tree.parent_user_id,
                tree.position,
                tree.depth,

                u.public_id,
                u.first_name,
                u.last_name,

                sponsor.public_id AS sponsor_public_id,

                left_user.public_id AS left_branch_public_id,
                right_user.public_id AS right_branch_public_id,

                COALESCE(
                    volumes.left_volume_with_upgrade,
                    0
                )::text AS left_volume,

                COALESCE(
                    volumes.right_volume_with_upgrade,
                    0
                )::text AS right_volume,

                COALESCE(
                    u.current_rank,
                    -1
                ) AS rank,

                u.created_at AS registered_at

            FROM tree

            INNER JOIN users u
                ON u.id = tree.user_id

            LEFT JOIN users sponsor
                ON sponsor.id = u.sponsor_id

            LEFT JOIN binary_tree_nodes left_node
                ON left_node.parent_user_id = tree.user_id
                AND left_node.position = 'left'

            LEFT JOIN users left_user
                ON left_user.id = left_node.user_id

            LEFT JOIN binary_tree_nodes right_node
                ON right_node.parent_user_id = tree.user_id
                AND right_node.position = 'right'

            LEFT JOIN users right_user
                ON right_user.id = right_node.user_id

            LEFT JOIN binary_tree_volumes volumes
                ON volumes.user_id = tree.user_id

            ORDER BY
                tree.depth,
                tree.user_id
            SQL,
            [
                $ownerUserId,
                $rootPublicId,
                $maxDepth,
            ],
        );
    }

    public function searchDownline(
        int $ownerUserId,
        string $query,
        int $limit,
    ): array {
        $digits = preg_replace(
            '/\D+/',
            '',
            $query,
        ) ?? '';

        return DB::select(
            <<<'SQL'
            WITH RECURSIVE
            params AS (
                SELECT
                    CAST(? AS BIGINT) AS owner_user_id,
                    CAST(? AS TEXT) AS query,
                    CAST(? AS TEXT) AS digits,
                    CAST(? AS INTEGER) AS result_limit
            ),

            downline AS (
                SELECT child.user_id
                FROM binary_tree_nodes child
                WHERE child.parent_user_id = (
                    SELECT owner_user_id
                    FROM params
                )

                UNION ALL

                SELECT child.user_id
                FROM binary_tree_nodes child

                INNER JOIN downline parent
                    ON child.parent_user_id = parent.user_id
            )

            SELECT
                u.public_id,
                u.first_name,
                u.last_name

            FROM downline d

            INNER JOIN users u
                ON u.id = d.user_id

            WHERE
                u.public_id ILIKE (
                    SELECT query || '%'
                    FROM params
                )

                OR (
                    (
                        SELECT digits
                        FROM params
                    ) <> ''

                    AND REGEXP_REPLACE(
                        u.phone,
                        '[^0-9]',
                        '',
                        'g'
                    ) LIKE (
                        SELECT digits || '%'
                        FROM params
                    )
                )

                OR CONCAT_WS(
                    ' ',
                    u.first_name,
                    u.last_name
                ) ILIKE (
                    SELECT '%' || query || '%'
                    FROM params
                )

                OR CONCAT_WS(
                    ' ',
                    u.last_name,
                    u.first_name
                ) ILIKE (
                    SELECT '%' || query || '%'
                    FROM params
                )

            ORDER BY
                CASE
                    WHEN u.public_id = (
                        SELECT query
                        FROM params
                    ) THEN 0

                    WHEN REGEXP_REPLACE(
                        u.phone,
                        '[^0-9]',
                        '',
                        'g'
                    ) = (
                        SELECT digits
                        FROM params
                    ) THEN 1

                    ELSE 2
                END,

                u.first_name,
                u.last_name

            LIMIT (
                SELECT result_limit
                FROM params
            )
            SQL,
            [
                $ownerUserId,
                $query,
                $digits,
                $limit,
            ],
        );
    }

    public function isPlaced(
        int $userId,
    ): bool {
        return DB::table('binary_tree_nodes')
            ->where('user_id', $userId)
            ->exists();
    }

    public function getUpgradeVolumes(
        int $userId,
    ): array {
        $row = DB::selectOne(
            <<<'SQL'
            SELECT
                COALESCE(
                    left_volume_with_upgrade,
                    0
                )::text AS left_volume,

                COALESCE(
                    right_volume_with_upgrade,
                    0
                )::text AS right_volume

            FROM binary_tree_volumes

            WHERE user_id = ?
            SQL,
            [
                $userId,
            ],
        );

        if (! $row) {
            return [
                'left' => '0',
                'right' => '0',
            ];
        }

        return [
            'left' => $row->left_volume,
            'right' => $row->right_volume,
        ];
    }

    public function getDirectPartners(
        int $userId,
    ): array {
        return DB::select(
            <<<'SQL'
            SELECT
                u.public_id,
                u.first_name,
                u.last_name,

                COALESCE(
                    u.current_rank,
                    -1
                ) AS rank

            FROM users u

            WHERE u.sponsor_id = ?

              AND u.deleted_at IS NULL

            ORDER BY
                u.current_rank DESC NULLS LAST,
                u.first_name,
                u.last_name
            SQL,
            [
                $userId,
            ],
        );
    }

    public function getPersonalPartners(
        int $userId,
        string $query,
        int $limit,
        int $offset,
    ): array {
        $query = trim($query);

        $digits = preg_replace(
            '/\D+/',
            '',
            $query,
        ) ?? '';

        $builder = DB::table('users as u')
            ->where(
                'u.sponsor_id',
                $userId,
            )
            ->whereNull(
                'u.deleted_at',
            );

        if ($query !== '') {
            $builder->where(
                function ($builder) use (
                    $query,
                    $digits,
                ): void {
                    $builder
                        ->whereRaw(
                            'u.public_id ILIKE ?',
                            [
                                $query.'%',
                            ],
                        )

                        ->orWhereRaw(
                            <<<'SQL'
                            (
                                ? <> ''
                                AND REGEXP_REPLACE(
                                    u.phone,
                                    '[^0-9]',
                                    '',
                                    'g'
                                ) LIKE ?
                            )
                            SQL,
                            [
                                $digits,
                                $digits.'%',
                            ],
                        )

                        ->orWhereRaw(
                            <<<'SQL'
                            CONCAT_WS(
                                ' ',
                                u.first_name,
                                u.last_name
                            ) ILIKE ?
                            SQL,
                            [
                                '%'.$query.'%',
                            ],
                        )

                        ->orWhereRaw(
                            <<<'SQL'
                            CONCAT_WS(
                                ' ',
                                u.last_name,
                                u.first_name
                            ) ILIKE ?
                            SQL,
                            [
                                '%'.$query.'%',
                            ],
                        );
                },
            );
        }

        $total = (clone $builder)
            ->count();

        $rows = $builder
            ->select([
                'u.id',
                'u.public_id',
                'u.first_name',
                'u.last_name',
                'u.created_at',
            ])

            ->orderByRaw(
                <<<'SQL'
                CASE
                    WHEN u.public_id = ? THEN 0

                    WHEN
                        ? <> ''
                        AND REGEXP_REPLACE(
                            u.phone,
                            '[^0-9]',
                            '',
                            'g'
                        ) = ?
                    THEN 1

                    ELSE 2
                END
                SQL,
                [
                    $query,
                    $digits,
                    $digits,
                ],
            )

            ->orderByDesc(
                'u.created_at',
            )

            ->orderByDesc(
                'u.id',
            )

            ->limit($limit)

            ->offset($offset)

            ->get();

        return [
            'items' => $rows,
            'total' => (int) $total,
        ];
    }

    /**
     * The linear (sponsorship) downline of a user, the user included at depth 0, with the period PV of active members.
     *
     * @return list<object{user_id: int, sponsor_id: int|null, depth: int, pv: string|null}>
     */
    public function linearDownline(int $rootUserId, int $periodId): array
    {
        return DB::select(<<<'SQL'
            WITH RECURSIVE downline AS (
                SELECT id AS user_id, sponsor_id, 0 AS depth, ARRAY[id] AS path FROM users WHERE id = ?
                UNION ALL
                SELECT u.id, u.sponsor_id, d.depth + 1, d.path || u.id
                FROM users u JOIN downline d ON u.sponsor_id = d.user_id
                WHERE NOT u.id = ANY(d.path)
            )
            SELECT d.user_id, d.sponsor_id, d.depth, a.personal_pv AS pv
            FROM downline d
            LEFT JOIN user_period_activities a ON a.user_id = d.user_id AND a.activity_period_id = ? AND a.is_active
            ORDER BY d.depth, d.user_id
            SQL, [$rootUserId, $periodId]);
    }

    /** Whether the user is the owner or one of the owner's linear (sponsorship) downline. */
    public function isInLinearDownline(int $ownerUserId, int $userId): bool
    {
        if ($ownerUserId === $userId) {
            return true;
        }

        return (bool) DB::selectOne(<<<'SQL'
            WITH RECURSIVE upline AS (
                SELECT sponsor_id, ARRAY[id] AS path FROM users WHERE id = ?
                UNION ALL
                SELECT u.sponsor_id, up.path || u.id
                FROM users u JOIN upline up ON u.id = up.sponsor_id
                WHERE NOT u.id = ANY(up.path)
            )
            SELECT EXISTS (SELECT 1 FROM upline WHERE sponsor_id = ?) AS found
            SQL, [$userId, $ownerUserId])->found;
    }
}
