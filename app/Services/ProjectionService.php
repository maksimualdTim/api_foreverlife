<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ActivityPeriod;
use App\Models\OrderItem;
use App\Models\PvEvent;
use App\Models\User;
use App\Models\UserPeriodActivity;
use App\Models\VolumeContribution;
use App\Repositories\TreeRepository;
use App\Services\Tree\StatusService;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class ProjectionService
{
    public function __construct(private readonly TreeRepository $tree, private readonly StatusService $ranks) {}

    /** @param array<int>|null $purchaserIds null is reserved for explicit reconciliation/final settlement. */
    public function reconcile(ActivityPeriod $period, ?array $purchaserIds = null, bool $final = false): void
    {
        DB::transaction(function () use ($period, $purchaserIds, $final): void {
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['mlm:period:'.$period->id]);
            $status = $period->fresh()->status;
            if ($status === 'settled' || ($status === 'calculating' && ! $final)) {
                return;
            }
            DB::select("SELECT pg_advisory_xact_lock_shared(hashtextextended('tree-topology', 0))");
            $sourceIds = $purchaserIds ?? User::where('role', 'partner')->pluck('id')->all();
            $sourceIds = array_values(array_unique(array_map('intval', $sourceIds)));
            $ancestors = $this->tree->ancestorsOf($sourceIds);
            $contributors = array_values(array_unique([...$sourceIds, ...array_map(fn (object $row): int => (int) $row->ancestor_id, $ancestors)]));
            $sponsors = User::whereIn('id', $contributors)->whereNotNull('sponsor_id')->pluck('sponsor_id')->all();
            $affected = array_values(array_unique([...$contributors, ...$sponsors]));
            foreach (array_chunk($affected, 500) as $ids) {
                $this->refreshActivity($period, $ids);
            }
            foreach (array_chunk($contributors, 250) as $ids) {
                $this->reconcileContributions($period, $ids);
            }
            foreach (array_chunk($affected, 500) as $ids) {
                $this->refreshBonuses($period, $ids);
            }
            $qualified = UserPeriodActivity::where('activity_period_id', $period->id)->whereIn('user_id', $contributors)->where('is_active', true)->where('personal_pv', '>', 0)->pluck('user_id')->all();
            $this->ranks->recalculate($contributors, $qualified);
        }, attempts: 3);
    }

    /** @param array<int> $ids */
    private function refreshActivity(ActivityPeriod $period, array $ids): void
    {
        $volumes = PvEvent::where('activity_period_id', $period->id)->whereIn('user_id', $ids)
            ->selectRaw('user_id, SUM(amount) AS personal, COALESCE(SUM(amount) FILTER (WHERE NOT is_upgrade), 0) AS ordinary')
            ->groupBy('user_id')->get()->keyBy('user_id');
        $packages = OrderItem::join('orders', 'orders.id', '=', 'order_items.order_id')->whereIn('orders.user_id', $ids)
            ->where('orders.wallet', 'regular_balance')->whereNull('orders.legacy_id')->whereIn('order_items.type', ['package_purchase', 'package_upgrade'])
            ->where('orders.created_at', '<', $period->ends_at)->whereRaw("(order_items.snapshot->>'expires_at')::timestamptz > ?", [$period->starts_at])
            ->whereNotExists(function ($query) use ($period): void {
                $query->selectRaw('1')->from('package_entitlements as entitlement')->join('order_items as upgrade', 'upgrade.id', '=', 'entitlement.upgrade_item_id')
                    ->join('orders as upgraded_order', 'upgraded_order.id', '=', 'upgrade.order_id')
                    ->whereColumn('entitlement.order_item_id', 'order_items.id')->where('upgraded_order.created_at', '<', $period->ends_at);
            })->get(['orders.user_id', 'order_items.snapshot'])->groupBy('user_id');
        $rows = [];
        foreach (User::whereIn('id', $ids)->get(['id']) as $user) {
            $personal = (string) ($volumes->get($user->id)?->personal ?? '0');
            $program = 'A';
            $expiration = null;
            foreach ($packages->get($user->id, collect()) as $item) {
                $snapshot = $item->snapshot;
                if (in_array($snapshot['program'] ?? '', ['B', 'C'], true) && $snapshot['program'] >= $program) {
                    $candidate = CarbonImmutable::parse($snapshot['expires_at']);
                    if ($snapshot['program'] > $program || $expiration === null || $candidate->greaterThan($expiration)) {
                        $program = $snapshot['program'];
                        $expiration = $candidate;
                    }
                }
            }
            $rows[] = ['user_id' => $user->id, 'activity_period_id' => $period->id, 'program' => $program,
                'is_active' => $program !== 'A' || BigDecimal::of($personal)->isGreaterThanOrEqualTo('25'),
                'personal_pv' => $personal, 'personal_pv_without_upgrade' => (string) ($volumes->get($user->id)?->ordinary ?? '0'),
                'expires_at' => $expiration, 'recalculated_at' => now()];
        }
        if ($rows !== []) {
            UserPeriodActivity::upsert($rows, ['user_id', 'activity_period_id'], ['program', 'is_active', 'personal_pv', 'personal_pv_without_upgrade', 'expires_at', 'recalculated_at']);
        }
        $first = PvEvent::whereIn('user_id', $ids)->selectRaw('DISTINCT ON (user_id) user_id, activity_period_id')->orderBy('user_id')->orderBy('occurred_at')->orderBy('id')->get();
        foreach ($first as $event) {
            DB::table('users')->where('id', $event->user_id)->where(function ($query) use ($event): void {
                $query->whereNull('first_qualifying_period_id')->orWhere('first_qualifying_period_id', '<>', $event->activity_period_id);
            })->update(['first_qualifying_period_id' => $event->activity_period_id]);
        }
    }

    /** @param array<int> $ids */
    private function reconcileContributions(ActivityPeriod $period, array $ids): void
    {
        $activities = UserPeriodActivity::where('activity_period_id', $period->id)->whereIn('user_id', $ids)->get()->keyBy('user_id');
        $previous = VolumeContribution::where('activity_period_id', $period->id)->whereIn('purchaser_id', $ids)->get()->keyBy(fn ($row): string => $row->purchaser_id.':'.$row->ancestor_id);
        $targets = [];
        foreach ($this->tree->ancestorsOf($ids) as $ancestor) {
            $activity = $activities->get($ancestor->purchaser_id);
            $targets[$ancestor->purchaser_id.':'.$ancestor->ancestor_id] = ['purchaser_id' => (int) $ancestor->purchaser_id, 'ancestor_id' => (int) $ancestor->ancestor_id,
                'side' => $ancestor->side, 'with_upgrade' => $activity?->is_active ? $activity->personal_pv : '0.00',
                'without_upgrade' => $activity?->is_active ? $activity->personal_pv_without_upgrade : '0.00'];
        }
        foreach ($previous as $key => $row) {
            if (! isset($targets[$key])) {
                $targets[$key] = ['purchaser_id' => $row->purchaser_id, 'ancestor_id' => $row->ancestor_id, 'side' => $row->side, 'with_upgrade' => '0.00', 'without_upgrade' => '0.00'];
            }
        }
        foreach ($targets as $key => $target) {
            $old = $previous->get($key);
            if ($old === null && BigDecimal::of($target['with_upgrade'])->isZero() && BigDecimal::of($target['without_upgrade'])->isZero()) {
                continue;
            }
            DB::table('binary_tree_volumes')->insertOrIgnore(['user_id' => $target['ancestor_id'], 'updated_at' => now()]);
            $volume = DB::table('binary_tree_volumes')->where('user_id', $target['ancestor_id'])->first();
            DB::table('rank_volume_baselines')->insertOrIgnore(['user_id' => $target['ancestor_id'], 'captured_at' => now(),
                ...collect((array) $volume)->only(['left_volume_with_upgrade', 'right_volume_with_upgrade', 'left_volume_without_upgrade', 'right_volume_without_upgrade'])->all()]);
            if ($old !== null && $old->side !== $target['side']) {
                foreach (['with_upgrade', 'without_upgrade'] as $stream) {
                    $column = $old->side.'_volume_'.$stream;
                    DB::update("UPDATE binary_tree_volumes SET {$column} = {$column} - CAST(? AS NUMERIC), updated_at = ? WHERE user_id = ?", [$old->{$stream}, now(), $target['ancestor_id']]);
                }
            }
            foreach (['with_upgrade', 'without_upgrade'] as $stream) {
                $delta = BigDecimal::of($target[$stream])->minus($old !== null && $old->side === $target['side'] ? $old->{$stream} : '0');
                if (! $delta->isZero()) {
                    $column = $target['side'].'_volume_'.$stream;
                    DB::update("UPDATE binary_tree_volumes SET {$column} = {$column} + CAST(? AS NUMERIC), updated_at = ? WHERE user_id = ?", [(string) $delta, now(), $target['ancestor_id']]);
                }
            }
            VolumeContribution::updateOrCreate(['activity_period_id' => $period->id, 'purchaser_id' => $target['purchaser_id'], 'ancestor_id' => $target['ancestor_id']], $target);
        }
    }

    /** @param array<int> $ids */
    private function refreshBonuses(ActivityPeriod $period, array $ids): void
    {
        $branches = VolumeContribution::where('activity_period_id', $period->id)->whereIn('ancestor_id', $ids)->groupBy('ancestor_id')
            ->selectRaw("ancestor_id, COALESCE(SUM(with_upgrade) FILTER (WHERE side='left'),0) AS l, COALESCE(SUM(with_upgrade) FILTER (WHERE side='right'),0) AS r, COALESCE(SUM(without_upgrade) FILTER (WHERE side='left'),0) AS lw, COALESCE(SUM(without_upgrade) FILTER (WHERE side='right'),0) AS rw")
            ->get()->keyBy('ancestor_id');
        $invite = DB::table('pv_events as e')->join('users as u', 'u.id', '=', 'e.user_id')->where('e.activity_period_id', $period->id)
            ->whereIn('u.sponsor_id', $ids)->where('u.first_qualifying_period_id', $period->id)
            // A partner who bought a package in the legacy system already earned their sponsor the hamkor (invite) bonus.
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('orders as legacy')->whereColumn('legacy.user_id', 'u.id')->whereNotNull('legacy.legacy_id'))
            ->groupBy('u.sponsor_id')->selectRaw('u.sponsor_id, SUM(e.amount) AS pv')->pluck('pv', 'sponsor_id');
        $children = DB::table('binary_tree_nodes')->whereIn('parent_user_id', $ids)->get(['user_id', 'parent_user_id', 'position']);
        $childPrograms = UserPeriodActivity::where('activity_period_id', $period->id)->whereIn('user_id', $children->pluck('user_id')->all())->pluck('program', 'user_id');
        $childProgramBySide = [];
        foreach ($children as $child) {
            $childProgramBySide[$child->parent_user_id][$child->position] = $childPrograms->get($child->user_id, 'A');
        }
        $updates = [];
        foreach (UserPeriodActivity::where('activity_period_id', $period->id)->whereIn('user_id', $ids)->get() as $activity) {
            $branch = $branches->get($activity->user_id);
            $left = (string) ($branch?->l ?? '0');
            $right = (string) ($branch?->r ?? '0');
            $matchedSide = BigDecimal::of($left)->isLessThan($right) ? 'left' : 'right';
            $matched = $matchedSide === 'left' ? $left : $right;
            $rate = match ($activity->program) {
                'B' => '10', 'C' => '12', default => '8'
            };
            $binaryRate = $this->binaryRate($activity->program, $childProgramBySide[$activity->user_id][$matchedSide] ?? 'A');
            $cashbackRate = '0';
            foreach ($period->cashback_tiers as $tier) {
                if (BigDecimal::of($activity->personal_pv)->isGreaterThanOrEqualTo($tier['minimum'])) {
                    $cashbackRate = $tier['rate'];
                }
            }
            $values = ['left_pv' => $left, 'right_pv' => $right, 'left_pv_without_upgrade' => (string) ($branch?->lw ?? '0'), 'right_pv_without_upgrade' => (string) ($branch?->rw ?? '0'),
                'cashback' => $activity->is_active ? $this->percentage($activity->personal_pv, $cashbackRate) : '0.00',
                'invite' => $activity->is_active ? $this->percentage((string) $invite->get($activity->user_id, '0'), $rate) : '0.00',
                'binary' => $activity->is_active ? $this->percentage($matched, $binaryRate) : '0.00', 'recalculated_at' => now()];
            $updates[] = ['user_id' => $activity->user_id, 'activity_period_id' => $period->id, ...$values];
            if ($period->starts_at->lessThanOrEqualTo(now()) && $period->ends_at->greaterThan(now())) {
                $expected = (string) BigDecimal::of($values['cashback'])->plus($values['invite'])->plus($values['binary']);
                DB::table('users')->where('id', $activity->user_id)->where('expected_income', '<>', $expected)->update(['expected_income' => $expected]);
            }
        }
        if ($updates !== []) {
            UserPeriodActivity::upsert($updates, ['user_id', 'activity_period_id'], ['left_pv', 'right_pv', 'left_pv_without_upgrade', 'right_pv_without_upgrade', 'cashback', 'invite', 'binary', 'recalculated_at']);
        }
    }

    /**
     * Step (binary) bonus: B and C partners earn 12% only when the direct child heading the paid (weaker)
     * branch is itself on program B or C; otherwise every partner earns the program A rate of 8%.
     */
    private function binaryRate(string $program, string $paidBranchChildProgram): string
    {
        return in_array($program, ['B', 'C'], true) && in_array($paidBranchChildProgram, ['B', 'C'], true) ? '12' : '8';
    }

    private function percentage(string $pv, string $rate): string
    {
        return (string) BigDecimal::of($pv)->multipliedBy($rate)->dividedBy('100', 2, RoundingMode::HalfUp);
    }
}
