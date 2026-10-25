<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\GiftUserIndexRequest;
use App\Http\Requests\Admin\UpdateGiftStatusRequest;
use App\Models\User;
use App\Services\ActivityPeriodService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * Gifts: administrators and managers mark which partners have received
 * their gift (legacy /admin/gift/users).
 */
final class GiftController extends Controller
{
    private const DEFAULT_LIMIT = 20;

    public function index(
        GiftUserIndexRequest $request,
    ): JsonResponse {
        $filters = $request->validated();

        $limit = (int) ($filters['limit'] ?? self::DEFAULT_LIMIT);
        $page = (int) ($filters['page'] ?? 1);

        $query = User::query()
            ->select([
                'users.id',
                'users.public_id',
                'users.first_name',
                'users.last_name',
                'users.phone',
                'users.gift_received',
                'users.gifted_at',
                'users.current_rank',
            ])
            ->selectSub(
                DB::table('user_rank_history')
                    ->whereColumn('user_rank_history.user_id', 'users.id')
                    ->selectRaw('MAX(user_rank_history.awarded_at)'),
                'status_awarded_at',
            );

        $this->applyFilters($query, $filters);

        $total = (clone $query)->toBase()->getCountForPagination();

        $items = $query
            ->orderByDesc('users.id')
            ->forPage($page, $limit)
            ->get()
            ->map(
                static fn (User $user): array => [
                    'id' => $user->public_id,

                    'fio' => trim("{$user->first_name} {$user->last_name}"),

                    'phone' => $user->phone,

                    'is_gift' => (bool) $user->gift_received,

                    'gift_at' => $user->gifted_at?->toISOString(),

                    'status' => $user->current_rank,

                    'status_awarded_at' => $user->getAttribute('status_awarded_at') !== null
                        ? CarbonImmutable::parse($user->getAttribute('status_awarded_at'))->toISOString()
                        : null,
                ],
            );

        return response()->json([
            'items' => $items,
            'total' => $total,
        ]);
    }

    public function update(
        UpdateGiftStatusRequest $request,
    ): JsonResponse {
        $data = $request->validated();
        $checked = (bool) $data['checked'];

        User::query()
            ->where('public_id', $data['user_id'])
            ->update([
                'gift_received' => $checked,
                'gifted_at' => $checked ? now() : null,
            ]);

        return response()->json([
            'success' => true,
            'message' => 'Gift status updated successfully',
        ]);
    }

    /**
     * @param  array{q?: ?string, is_gift?: ?string, status?: ?int, status_date_from?: ?string, status_date_to?: ?string}  $filters
     */
    private function applyFilters(
        Builder $query,
        array $filters,
    ): void {
        match ($filters['is_gift'] ?? null) {
            'yes' => $query->where('users.gift_received', true),
            'no' => $query->where('users.gift_received', false),
            default => null,
        };

        if (isset($filters['status'])) {
            $status = (int) $filters['status'];

            $query->where(
                static fn (Builder $query) => $status === -1
                    ? $query->where('users.current_rank', -1)->orWhereNull('users.current_rank')
                    : $query->where('users.current_rank', $status),
            );
        }

        $from = $filters['status_date_from'] ?? null;
        $to = $filters['status_date_to'] ?? null;

        if ($from !== null || $to !== null) {
            // Days are picked in the office time zone.
            $query->whereExists(
                static function ($history) use ($from, $to): void {
                    $history
                        ->selectRaw('1')
                        ->from('user_rank_history')
                        ->whereColumn('user_rank_history.user_id', 'users.id');

                    if ($from !== null) {
                        $history->havingRaw(
                            'MAX(user_rank_history.awarded_at) >= ?',
                            [CarbonImmutable::parse($from, ActivityPeriodService::TIMEZONE)->startOfDay()->utc()],
                        );
                    }

                    if ($to !== null) {
                        $history->havingRaw(
                            'MAX(user_rank_history.awarded_at) < ?',
                            [CarbonImmutable::parse($to, ActivityPeriodService::TIMEZONE)->addDay()->startOfDay()->utc()],
                        );
                    }
                },
            );
        }

        $search = $filters['q'] ?? null;

        if ($search === null) {
            return;
        }

        $like = "%{$search}%";
        $digits = preg_replace('/\D+/', '', $search);

        $query->where(
            static function (Builder $query) use ($like, $digits): void {
                $query
                    ->where('users.public_id', 'ILIKE', $like)
                    ->orWhereRaw("CONCAT_WS(' ', users.first_name, users.last_name) ILIKE ?", [$like])
                    ->orWhereRaw("CONCAT_WS(' ', users.last_name, users.first_name) ILIKE ?", [$like])
                    ->orWhere('users.phone', 'ILIKE', $like);

                if ($digits !== '') {
                    $query->orWhereRaw(
                        "REGEXP_REPLACE(users.phone, '[^0-9]', '', 'g') LIKE ?",
                        ["%{$digits}%"],
                    );
                }
            },
        );
    }
}
