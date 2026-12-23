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

    /** Partners waiting for placement: they have no node, or (legacy import) a node without a parent. */
    public function available(User $sponsor, string $query = '', int $perPage = 30): LengthAwarePaginator
    {
        return User::where('sponsor_id', $sponsor->id)->where('role', 'partner')->where('status', UserStatus::Active)->whereNull('banned_at')->whereDoesntHave('treeNode', fn ($node) => $node->whereNotNull('parent_user_id'))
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
            $ancestors = array_column(DB::select(<<<'SQL'
                WITH RECURSIVE ancestors AS (
                    SELECT user_id, parent_user_id, ARRAY[user_id] AS path FROM binary_tree_nodes WHERE user_id = ?
                    UNION ALL
                    SELECT n.user_id, n.parent_user_id, a.path || n.user_id FROM ancestors a JOIN binary_tree_nodes n ON n.user_id = a.parent_user_id WHERE NOT n.user_id = ANY(a.path)
                ) SELECT user_id FROM ancestors
                SQL, [$parent->id]), 'user_id');
            if (! in_array($actor->id, $ancestors, true)) {
                throw new AuthorizationException;
            }
            BinaryTreeNode::where('user_id', $parent->id)->lockForUpdate()->firstOrFail();
            $node = BinaryTreeNode::where('user_id', $partner->id)->lockForUpdate()->first();
            if ($node?->parent_user_id !== null || in_array($partner->id, $ancestors, true) || BinaryTreeNode::where('parent_user_id', $parent->id)->where('position', $side)->exists()) {
                throw ValidationException::withMessages(['partner_public_id' => __('commerce.placementConflict')]);
            }
            BinaryTreeNode::updateOrCreate(['user_id' => $partner->id], ['parent_user_id' => $parent->id, 'position' => $side, 'placed_at' => now()]);
            foreach ($this->openPeriodPurchases($partner) as $purchase) {
                $key = 'placement:'.$partner->id.':'.$purchase->period_id.($purchase->user_id === $partner->id ? '' : ':'.$purchase->user_id);
                $this->outbox->record($key, 'recalculate', ['period_id' => $purchase->period_id, 'user_id' => $purchase->user_id]);
            }

            return $partner;
        }, attempts: 3);
    }

    /**
     * Who bought in the open periods within the branch being attached: an imported partner may already have a branch of their own.
     *
     * @return list<object{user_id: int, period_id: int}>
     */
    private function openPeriodPurchases(User $partner): array
    {
        return DB::select(<<<'SQL'
            WITH RECURSIVE branch AS (
                SELECT user_id FROM binary_tree_nodes WHERE user_id = ?
                UNION
                SELECT n.user_id FROM binary_tree_nodes n JOIN branch b ON n.parent_user_id = b.user_id
            ) SELECT DISTINCT e.user_id, p.id AS period_id
            FROM branch b JOIN pv_events e ON e.user_id = b.user_id JOIN activity_periods p ON p.id = e.activity_period_id
            WHERE p.status = 'open' ORDER BY period_id, e.user_id
            SQL, [$partner->id]);
    }
}
