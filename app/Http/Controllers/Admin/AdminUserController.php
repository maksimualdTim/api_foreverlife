<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\PartnerRank;
use App\Enums\UserStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdminUserIndexRequest;
use App\Http\Requests\Admin\UpdateAdminUserRequest;
use App\Models\User;
use App\Models\UserProgram;
use App\Services\ActivityPeriodService;
use App\Services\ProgramService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;

final class AdminUserController extends Controller
{
    private const PER_PAGE = 50;

    /** Inactive and banned partners receive no bonuses, whatever their last projection was. Only the Hamkor bonus carried over at the import needs no activity. */
    private const EXPECTED_INCOME = 'CASE WHEN users.banned_at IS NOT NULL THEN 0 WHEN active_program.program IS NULL THEN COALESCE((SELECT SUM(amount) FROM legacy_hamkor_balances WHERE user_id = users.id AND bonus_settlement_id IS NULL), 0) ELSE users.expected_income END';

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

        $activity = $filters['activity'] ?? null;
        $program = $filters['program'] ?? null;
        $expiresFrom = $filters['expires_from'] ?? null;
        $expiresTo = $filters['expires_to'] ?? null;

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
            ->leftJoinLateral(
                $this->activeProgram(),
                'active_program',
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
                'users.current_rank',
                'users.role',
                'users.market',

                'users.banned_at',
                'users.created_at',

                'sponsor.public_id as sponsor_public_id',

                'active_program.program as program',
                'active_program.expires_at as program_expires_at',
            ])
            ->selectRaw(self::EXPECTED_INCOME.' AS payable_income')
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

        match ($activity) {
            'active' => $query->whereNotNull(
                'active_program.program',
            ),

            'inactive' => $query->whereNull(
                'active_program.program',
            ),

            default => null,
        };

        if ($program !== null) {
            $query->where(
                'active_program.program',
                $program,
            );
        }

        if ($expiresFrom !== null) {
            $query->where(
                'active_program.expires_at',
                '>=',
                $this->startOfDay($expiresFrom),
            );
        }

        if ($expiresTo !== null) {
            $query->where(
                'active_program.expires_at',
                '<',
                $this->startOfDay($expiresTo)->addDay(),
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
                        $user->getAttribute(
                            'payable_income',
                        ) ?? '0'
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

                    'isActive' => $user->getAttribute(
                        'program',
                    ) !== null,

                    'program' => $user->getAttribute(
                        'program',
                    ),

                    'programExpiresAt' => $user->getAttribute(
                        'program',
                    ) !== null
                        ? CarbonImmutable::parse(
                            $user->getAttribute(
                                'program_expires_at',
                            ),
                        )->toISOString()
                        : null,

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

                    'activity' => $activity,

                    'program' => $program,

                    'expires_from' => $expiresFrom,

                    'expires_to' => $expiresTo,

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
            // Bans imported from the legacy system also block the account by its status.
            'status' => $user->status === UserStatus::Blocked ? UserStatus::Active : $user->status,
        ])->save();

        return response()->json(['status' => 'unbanned']);
    }

    /**
     * The package in effect now: the highest running program, as in ProgramService::activeAt().
     *
     * @return Builder<UserProgram>
     */
    private function activeProgram(): Builder
    {
        $now = ProgramService::utc(now());

        return UserProgram::query()
            ->select([
                'user_programs.program',
                'user_programs.expires_at',
            ])
            ->whereColumn(
                'user_programs.user_id',
                'users.id',
            )
            ->where('user_programs.activated_at', '<=', $now)
            ->where('user_programs.expires_at', '>', $now)
            ->orderByDesc('user_programs.program')
            ->orderByDesc('user_programs.expires_at')
            ->limit(1);
    }

    private function startOfDay(
        string $date,
    ): CarbonImmutable {
        return CarbonImmutable::parse(
            $date,
            ActivityPeriodService::TIMEZONE,
        )->startOfDay()->utc();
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

            'expected_income' => self::EXPECTED_INCOME,

            'left_volume' => 'volumes.left_volume_with_upgrade',

            'right_volume' => 'volumes.right_volume_with_upgrade',

            'left_volume_without_upgrade' => 'volumes.left_volume_without_upgrade',

            'right_volume_without_upgrade' => 'volumes.right_volume_without_upgrade',

            'program_expires_at' => 'active_program.expires_at',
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
