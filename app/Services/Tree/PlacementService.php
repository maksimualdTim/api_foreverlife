<?php

declare(strict_types=1);

namespace App\Services\Tree;

use App\Enums\UserStatus;
use App\Models\BinaryTreeNode;
use App\Models\User;
use App\Services\OutboxService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class PlacementService
{
    public function __construct(private readonly OutboxService $outbox) {}

    public function available(User $sponsor, string $query = '', int $perPage = 30): LengthAwarePaginator
    {
        return User::where('sponsor_id', $sponsor->id)->where('role', 'partner')->where('status', UserStatus::Active)->whereNull('banned_at')->whereDoesntHave('treeNode')
            ->when($query !== '', fn ($builder) => $builder->where(function ($builder) use ($query): void {
                $builder->where('public_id', 'ilike', $query.'%')->orWhereRaw("concat(first_name,' ',last_name) ILIKE ?", ['%'.$query.'%']);
            }))->select(['id', 'public_id', 'first_name', 'last_name'])->orderBy('id')->paginate(min(100, max(1, $perPage)));
    }

    public function place(User $actor, string $partnerPublicId, string $parentPublicId, string $side): User
    {
        if (! $actor->isPartner() || $actor->status !== UserStatus::Active || $actor->banned_at !== null) {
            throw new AuthorizationException;
        }
        if (! in_array($side, ['left', 'right'], true)) {
            throw ValidationException::withMessages(['side' => __('commerce.requestInvalid')]);
        }

        return DB::transaction(function () use ($actor, $partnerPublicId, $parentPublicId, $side): User {
            DB::select("SELECT pg_advisory_xact_lock(hashtextextended('tree-topology', 0))");
            $partner = User::where('sponsor_id', $actor->id)->where('public_id', $partnerPublicId)->where('role', 'partner')->where('status', UserStatus::Active)->whereNull('banned_at')->lockForUpdate()->firstOrFail();
            $parent = User::where('market', $actor->market)->where('public_id', $parentPublicId)->firstOrFail();
            $accessible = DB::select(<<<'SQL'
                WITH RECURSIVE ancestors AS (
                    SELECT user_id, parent_user_id, ARRAY[user_id] AS path FROM binary_tree_nodes WHERE user_id = ?
                    UNION ALL
                    SELECT n.user_id, n.parent_user_id, a.path || n.user_id FROM ancestors a JOIN binary_tree_nodes n ON n.user_id = a.parent_user_id WHERE NOT n.user_id = ANY(a.path)
                ) SELECT user_id FROM ancestors WHERE user_id = ?
                SQL, [$parent->id, $actor->id]);
            if ($accessible === []) {
                throw new AuthorizationException;
            }
            BinaryTreeNode::where('user_id', $parent->id)->lockForUpdate()->firstOrFail();
            if (BinaryTreeNode::where('user_id', $partner->id)->exists() || BinaryTreeNode::where('parent_user_id', $parent->id)->where('position', $side)->exists()) {
                throw ValidationException::withMessages(['partner_public_id' => __('commerce.placementConflict')]);
            }
            BinaryTreeNode::create(['user_id' => $partner->id, 'parent_user_id' => $parent->id, 'position' => $side, 'placed_at' => now()]);
            $periodIds = DB::table('pv_events as e')->join('activity_periods as p', 'p.id', '=', 'e.activity_period_id')->where('e.user_id', $partner->id)->where('p.status', 'open')->distinct()->pluck('p.id');
            foreach ($periodIds as $periodId) {
                $this->outbox->record('placement:'.$partner->id.':'.$periodId, 'recalculate', ['period_id' => $periodId, 'user_id' => $partner->id]);
            }

            return $partner;
        }, attempts: 3);
    }
}
