<?php

declare(strict_types=1);

namespace App\Services\Tree;

use App\Enums\UserStatus;
use App\Models\BinaryTreeNode;
use App\Models\PvEvent;
use App\Models\User;
use App\Repositories\TreeRepository;
use App\Services\ActivityPeriodService;
use App\Services\OutboxService;
use App\Services\StepVolumeService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class PlacementService
{
    public function __construct(private readonly OutboxService $outbox, private readonly TreeRepository $tree, private readonly StepVolumeService $stepVolumes, private readonly ActivityPeriodService $periods) {}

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
            $this->carryPurchases($partner);

            return $partner;
        }, attempts: 3);
    }

    /** Purchases made by the partner and their branch before the placement now count for everyone above them. */
    private function carryPurchases(User $partner): void
    {
        $events = PvEvent::whereIn('user_id', $this->tree->branchOf($partner->id))->orderBy('id')->get();
        if ($events->isEmpty()) {
            return;
        }
        $this->stepVolumes->creditPlacement($partner->id, $events);
        // The current period is always recalculated: it shows the expected step bonus of the ancestors.
        $purchases = $events->map(fn (PvEvent $event): array => [$event->activity_period_id, $event->user_id])->push([$this->periods->at()->id, $partner->id])->unique()->sort();
        foreach ($purchases as [$periodId, $userId]) {
            $key = 'placement:'.$partner->id.':'.$periodId.($userId === $partner->id ? '' : ':'.$userId);
            $this->outbox->record($key, 'recalculate', ['period_id' => $periodId, 'user_id' => $userId, 'placed' => true]);
        }
    }
}
