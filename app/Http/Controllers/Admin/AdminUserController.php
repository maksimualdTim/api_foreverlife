<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\PartnerRank;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdminUserIndexRequest;
use App\Http\Requests\Admin\UpdateAdminUserRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;

final class AdminUserController extends Controller
{
    private const PER_PAGE = 50;

    public function index(
        AdminUserIndexRequest $request,
    ): JsonResponse {
        $filters = $request->validated();

        $search = $filters['search'] ?? null;
        $rank = isset($filters['rank'])
            ? (int) $filters['rank']
            : null;

        $ban = $filters['ban'] ?? null;
        $market = $filters['market'] ?? null;

        $sort = $filters['sort'] ?? null;
        $direction = $filters['direction'] ?? 'desc';

        $query = User::query()
            ->leftJoin(
                'users as sponsor',
                'sponsor.id',
                '=',
                'users.sponsor_id',
            )
            ->leftJoin(
                'binary_tree_volumes as volumes',
                'volumes.user_id',
                '=',
                'users.id',
            )
            ->select([
                'users.id',
                'users.public_id',
                'users.first_name',
                'users.last_name',
                'users.phone',

                'users.balance',
                'users.gift_balance',
                'users.balance_review_required',
                'users.expected_income',

                'users.current_rank',
                'users.role',
                'users.market',

                'users.banned_at',
                'users.created_at',

                'sponsor.public_id as sponsor_public_id',
            ])
            ->selectRaw(
                '
                COALESCE(
                    volumes.left_volume_with_upgrade,
                    0
                ) AS left_volume
                ',
            )
            ->selectRaw(
                '
                COALESCE(
                    volumes.right_volume_with_upgrade,
                    0
                ) AS right_volume
                ',
            )
            ->selectRaw(
                '
                COALESCE(
                    volumes.left_volume_without_upgrade,
                    0
                ) AS left_volume_without_upgrade
                ',
            )
            ->selectRaw(
                '
                COALESCE(
                    volumes.right_volume_without_upgrade,
                    0
                ) AS right_volume_without_upgrade
                ',
            );

        $this->applySearch(
            $query,
            $search,
        );

        if ($rank !== null) {
            $query->where(
                'users.current_rank',
                $rank,
            );
        }

        match ($ban) {
            'banned' => $query->whereNotNull(
                'users.banned_at',
            ),

            'not_banned' => $query->whereNull(
                'users.banned_at',
            ),

            default => null,
        };

        if ($market !== null) {
            $query->where(
                'users.market',
                strtoupper($market),
            );
        }

        $this->applySorting(
            $query,
            $sort,
            $direction,
        );

        $users = $query
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        $users->withPath('/office/admin/users');

        $users->through(
            function (User $user): array {
                $rank = $user->current_rank !== null
                    ? PartnerRank::tryFrom(
                        (int) $user->current_rank,
                    )
                    : null;

                $role = $user->role;

                if ($role instanceof \BackedEnum) {
                    $role = $role->value;
                }

                return [
                    'id' => $user->public_id,

                    'firstName' => $user->first_name,

                    'lastName' => $user->last_name,

                    'phone' => $user->phone,

                    'market' => $user->market,

                    'balance' => (string) (
                        $user->balance ?? '0'
                    ),

                    'expectedIncome' => (string) (
                        $user->expected_income ?? '0'
                    ),
                    'giftBalance' => (string) $user->gift_balance,
                    'balanceReviewRequired' => $user->balance_review_required,

                    'sponsorId' => $user->getAttribute(
                        'sponsor_public_id',
                    ),

                    'rank' => $rank
                        ? [
                            'value' => $rank->value,

                            'label' => $rank->name(),
                        ]
                        : null,

                    'role' => (string) $role,

                    'leftVolume' => (string) (
                        $user->getAttribute(
                            'left_volume',
                        ) ?? '0'
                    ),

                    'rightVolume' => (string) (
                        $user->getAttribute(
                            'right_volume',
                        ) ?? '0'
                    ),

                    'leftVolumeWithoutUpgrade' => (string) (
                        $user->getAttribute(
                            'left_volume_without_upgrade',
                        ) ?? '0'
                    ),

                    'rightVolumeWithoutUpgrade' => (string) (
                        $user->getAttribute(
                            'right_volume_without_upgrade',
                        ) ?? '0'
                    ),

                    'isBanned' => $user->banned_at !== null,

                    'registeredAt' => $user->created_at
                        ?->toISOString(),
                ];
            },
        );

        return response()->json(
            [
                'users' => $users,

                'filters' => [
                    'search' => $search,

                    'rank' => $rank,

                    'ban' => $ban,

                    'market' => $market,

                    'sort' => $sort,

                    'direction' => $direction,
                ],
            ],
        );
    }

    public function update(
        UpdateAdminUserRequest $request,
        User $user,
    ): JsonResponse {
        $data = $request->validated();

        $user->forceFill([
            'first_name' => $data['first_name'],

            'last_name' => $data['last_name'],

            'phone' => $data['phone'],

            'role' => $data['role'] ?? $user->role,
        ])->save();

        return response()->json(['status' => 'updated']);
    }

    public function ban(
        User $user,
    ): JsonResponse {
        abort_if(
            $user->id === auth()->id(),
            422,
            'Нельзя заблокировать самого себя.',
        );

        if ($user->banned_at !== null) {
            return response()->json(['status' => 'banned']);
        }

        $user->forceFill([
            'banned_at' => now(),
            'banned_by' => auth()->id(),
        ])->save();

        return response()->json(['status' => 'banned']);
    }

    public function unban(
        User $user,
    ): JsonResponse {
        if ($user->banned_at === null) {
            return response()->json(['status' => 'unbanned']);
        }

        $user->forceFill([
            'banned_at' => null,
            'banned_by' => null,
        ])->save();

        return response()->json(['status' => 'unbanned']);
    }

    private function applySearch(
        Builder $query,
        ?string $search,
    ): void {
        if (! $search) {
            return;
        }

        $like = "%{$search}%";

        $digits = preg_replace(
            '/\D+/',
            '',
            $search,
        );

        $query->where(
            function (Builder $query) use (
                $like,
                $digits,
            ): void {
                $query
                    ->where(
                        'users.public_id',
                        'ILIKE',
                        $like,
                    )
                    ->orWhereRaw(
                        "
                        CONCAT_WS(
                            ' ',
                            users.first_name,
                            users.last_name
                        ) ILIKE ?
                        ",
                        [$like],
                    )
                    ->orWhereRaw(
                        "
                        CONCAT_WS(
                            ' ',
                            users.last_name,
                            users.first_name
                        ) ILIKE ?
                        ",
                        [$like],
                    )
                    ->orWhere(
                        'users.phone',
                        'ILIKE',
                        $like,
                    );

                if ($digits !== '') {
                    $query->orWhereRaw(
                        "
                        REGEXP_REPLACE(
                            users.phone,
                            '[^0-9]',
                            '',
                            'g'
                        ) LIKE ?
                        ",
                        ["%{$digits}%"],
                    );
                }
            },
        );
    }

    private function applySorting(
        Builder $query,
        ?string $sort,
        string $direction,
    ): void {
        $columns = [
            'balance' => 'users.balance',

            'expected_income' => 'users.expected_income',

            'left_volume' => 'volumes.left_volume_with_upgrade',

            'right_volume' => 'volumes.right_volume_with_upgrade',

            'left_volume_without_upgrade' => 'volumes.left_volume_without_upgrade',

            'right_volume_without_upgrade' => 'volumes.right_volume_without_upgrade',
        ];

        if (
            $sort === null ||
            ! isset($columns[$sort])
        ) {
            $query->orderByDesc(
                'users.id',
            );

            return;
        }

        $direction = $direction === 'asc'
            ? 'asc'
            : 'desc';

        // Column comes only from the whitelist above.
        $query->orderByRaw(
            sprintf(
                '%s %s NULLS LAST',
                $columns[$sort],
                $direction,
            ),
        );

        // Стабильная пагинация при одинаковых значениях.
        $query->orderByDesc(
            'users.id',
        );
    }
}
