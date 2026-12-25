<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ActivityPeriod;
use App\Models\PvEvent;
use App\Models\User;
use App\Models\UserPeriodActivity;
use App\Models\UserProgram;
use App\Models\VolumeContribution;
use App\Repositories\TreeRepository;
use App\Services\Tree\StatusService;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\DB;

final class ProjectionService
{
    public function __construct(private readonly TreeRepository $tree, private readonly StatusService $ranks, private readonly ProgramService $programs, private readonly BonusAccrualCalculator $calculator,
        private readonly PoolBonusCalculator $pool) {}

    /**
     * @param  array<int>|null  $purchaserIds  null is reserved for explicit reconciliation/final settlement.
     * @param  bool  $placed  The purchasers' branch was just placed in the tree, so a settled period still owes their volume to the new ancestors.
     */
    public function reconcile(ActivityPeriod $period, ?array $purchaserIds = null, bool $final = false, bool $placed = false): void
    {
        DB::transaction(function () use ($period, $purchaserIds, $final, $placed): void {
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['mlm:period:'.$period->id]);
            $status = $period->fresh()->status;
            if ($status === 'calculating' && ! $final) {
                return;
            }
            if ($status === 'settled') {
                if ($placed && $purchaserIds !== null) {
                    $this->carrySettledVolume($period, $purchaserIds);
                }

                return;
            }
            DB::select("SELECT pg_advisory_xact_lock_shared(hashtextextended('tree-topology', 0))");
            $sourceIds = $purchaserIds ?? User::where('role', 'partner')->pluck('id')->all();
            $sourceIds = array_values(array_unique(array_map('intval', $sourceIds)));
            $contributors = array_values(array_unique([...$sourceIds, ...$this->tree->ancestorIdsOf($sourceIds)]));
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
            // A purchase recounted after its period ended still earned the rank in that period; a placement earns it when it is made.
            $this->ranks->recalculate($contributors, $qualified, $placed ? now() : $this->referenceMoment($period));
        }, attempts: 3);
    }

    /**
     * Refreshes the expected pool bonus of an open period. A purchase anywhere in a network changes the share of each of its
     * participants, so this is done for everyone at once on a schedule and not with every purchase.
     */
    public function refreshPool(ActivityPeriod $period): void
    {
        $this->whileOpen($period, function () use ($period): void {
            $shares = $this->pool->shares($this->pool->calculate($period)['tiers']);
            // A participant may have no activity in the period yet.
            $this->refreshProjections($period, User::whereIn('id', array_keys($shares))
                ->whereNotIn('id', UserPeriodActivity::where('activity_period_id', $period->id)->select('user_id'))->orderBy('id')->pluck('id')->all());
            $this->storePool($period, $shares);
        });
    }

    /** Recounts the expected income of everyone who has any, so an accrual takes what it paid or burned out of it. */
    public function refreshExpectedIncome(ActivityPeriod $period): void
    {
        $this->whileOpen($period, function () use ($period): void {
            $this->refreshProjections($period, User::where('expected_income', '<>', 0)->orderBy('id')->pluck('id')->all());
        });
    }

    /** Runs the callback under the period's lock unless the period is closed. */
    private function whileOpen(ActivityPeriod $period, Closure $callback): void
    {
        DB::transaction(function () use ($period, $callback): void {
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['mlm:period:'.$period->id]);
            if (! in_array($period->fresh()->status, ['calculating', 'settled'], true)) {
                $callback();
            }
        }, attempts: 3);
    }

    /**
     * Activity and expected bonuses of these users alone, without the volume their purchases give to others.
     *
     * @param  array<int>  $userIds
     */
    private function refreshProjections(ActivityPeriod $period, array $userIds): void
    {
        foreach (array_chunk($userIds, 500) as $ids) {
            $this->refreshActivity($period, $ids);
            $this->refreshBonuses($period, $ids);
        }
    }

    /**
     * Records the pool shares of a period; partners without one get zero.
     *
     * @param  array<int, string>  $shares
     */
    public function storePool(ActivityPeriod $period, array $shares): void
    {
        $activities = UserPeriodActivity::where('activity_period_id', $period->id)
            ->where(fn ($query) => $query->where('pool', '>', 0)->orWhereIn('user_id', array_keys($shares)))->orderBy('user_id')->get();
        foreach ($activities as $activity) {
            $share = $shares[$activity->user_id] ?? '0.00';
            if (BigDecimal::of($activity->pool)->isEqualTo($share)) {
                continue;
            }
            $activity->update(['pool' => $share]);
            if ($this->isCurrent($period)) {
                $this->updateExpectedIncome($activity->user_id, $activity->only(['cashback', 'invite', 'binary', 'pool']));
            }
        }
    }

    /**
     * Adds a settled period's volume to the rank counters of the active ancestors who had none of it. The period's activity and bonuses stay frozen.
     *
     * @param  array<int>  $purchaserIds
     */
    private function carrySettledVolume(ActivityPeriod $period, array $purchaserIds): void
    {
        DB::select("SELECT pg_advisory_xact_lock_shared(hashtextextended('tree-topology', 0))");
        $this->reconcileContributions($period, $purchaserIds);
        $this->ranks->recalculate($this->tree->ancestorIdsOf($purchaserIds));
    }

    /** @param array<int> $ids */
    private function refreshActivity(ActivityPeriod $period, array $ids): void
    {
        $volumes = PvEvent::where('activity_period_id', $period->id)->whereIn('user_id', $ids)
            ->selectRaw('user_id, SUM(amount) AS personal, COALESCE(SUM(amount) FILTER (WHERE NOT is_upgrade), 0) AS ordinary')
            ->groupBy('user_id')->get()->keyBy('user_id');
        $reference = $this->referenceMoment($period);
        $programs = $this->programs->activeAt($ids, $reference);
        // Users whose program covered any part of the period stay active for it, so expiring later never shrinks the pool volume.
        $overlapping = UserProgram::whereIn('user_id', $ids)->where('activated_at', '<=', $reference)->where('expires_at', '>', $period->starts_at)
            ->orderBy('program')->orderBy('expires_at')->get()->keyBy('user_id');
        $rows = [];
        foreach (User::whereIn('id', $ids)->get(['id']) as $user) {
            $active = $programs[$user->id] ?? $overlapping->get($user->id);
            $rows[] = ['user_id' => $user->id, 'activity_period_id' => $period->id, 'program' => $active->program ?? 'A', 'is_active' => $active !== null,
                'personal_pv' => (string) ($volumes->get($user->id)?->personal ?? '0'), 'personal_pv_without_upgrade' => (string) ($volumes->get($user->id)?->ordinary ?? '0'),
                'expires_at' => $active?->expires_at, 'recalculated_at' => now()];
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

    /**
     * Rank volume follows the same credits as the step volume, so a partner gets none of a purchase that reached them while
     * they were inactive, not even after they become active.
     *
     * @param  array<int>  $ids
     */
    private function reconcileContributions(ActivityPeriod $period, array $ids): void
    {
        $previous = VolumeContribution::where('activity_period_id', $period->id)->whereIn('purchaser_id', $ids)->get()->keyBy(fn ($row): string => $row->purchaser_id.':'.$row->ancestor_id);
        $credits = DB::table('step_volume_credits as credit')->join('pv_events as event', 'event.id', '=', 'credit.pv_event_id')
            ->where('event.activity_period_id', $period->id)->whereIn('event.user_id', $ids)->groupBy('event.user_id', 'credit.user_id', 'credit.side')
            ->selectRaw('event.user_id AS purchaser_id, credit.user_id AS ancestor_id, credit.side, SUM(credit.amount) AS with_upgrade, COALESCE(SUM(credit.amount) FILTER (WHERE NOT event.is_upgrade), 0) AS without_upgrade')
            ->orderBy('event.user_id')->orderBy('credit.user_id')->get();
        $targets = [];
        foreach ($credits as $credit) {
            $targets[$credit->purchaser_id.':'.$credit->ancestor_id] = (array) $credit;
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
        $isCurrent = $this->isCurrent($period);
        $gift = $this->calculator->gift($ids, $period->starts_at, $period->ends_at, $period->cashback_tiers ?? []);
        $binary = $isCurrent ? $this->calculator->binary($ids, now()) : [];
        $invite = [];
        foreach ($isCurrent ? $this->calculator->invites($ids, now()) : [] as $line) {
            $invite[$line['sponsor_id']] = (string) BigDecimal::of($invite[$line['sponsor_id']] ?? '0')->plus($line['amount']);
        }
        foreach ($isCurrent ? $this->calculator->legacyHamkor($ids) : [] as $balance) {
            $invite[$balance->user_id] = (string) BigDecimal::of($invite[$balance->user_id] ?? '0')->plus($balance->amount);
        }
        $programs = $isCurrent ? $this->programs->activeAt($ids, now()) : [];
        $updates = [];
        foreach (UserPeriodActivity::where('activity_period_id', $period->id)->whereIn('user_id', $ids)->get() as $activity) {
            [$step, $hamkor] = $this->calculator->withinPayoutLimit($programs[$activity->user_id]->program ?? null, [$binary[$activity->user_id]['amount'] ?? '0.00', $invite[$activity->user_id] ?? '0.00']);
            $branch = $branches->get($activity->user_id);
            $values = ['left_pv' => (string) ($branch?->l ?? '0'), 'right_pv' => (string) ($branch?->r ?? '0'),
                'left_pv_without_upgrade' => (string) ($branch?->lw ?? '0'), 'right_pv_without_upgrade' => (string) ($branch?->rw ?? '0'),
                'cashback' => $gift[$activity->user_id]['amount'] ?? '0.00', 'invite' => (string) BigDecimal::of($hamkor)->toScale(2),
                'binary' => $step, 'recalculated_at' => now()];
            $updates[] = ['user_id' => $activity->user_id, 'activity_period_id' => $period->id, ...$values];
            if ($isCurrent) {
                $this->updateExpectedIncome($activity->user_id, [$values['cashback'], $values['invite'], $values['binary'], $activity->pool]);
            }
        }
        if ($updates !== []) {
            UserPeriodActivity::upsert($updates, ['user_id', 'activity_period_id'], ['left_pv', 'right_pv', 'left_pv_without_upgrade', 'right_pv_without_upgrade', 'cashback', 'invite', 'binary', 'recalculated_at']);
        }
    }

    private function isCurrent(ActivityPeriod $period): bool
    {
        return $period->starts_at->lessThanOrEqualTo(now()) && $period->ends_at->greaterThan(now());
    }

    /** @param  array<string>  $bonuses */
    private function updateExpectedIncome(int $userId, array $bonuses): void
    {
        $expected = (string) array_reduce($bonuses, fn (BigDecimal $sum, string $bonus): BigDecimal => $sum->plus($bonus), BigDecimal::zero());
        DB::table('users')->where('id', $userId)->where('expected_income', '<>', $expected)->update(['expected_income' => $expected]);
    }

    /** Activity is shown as of now for the current period, otherwise as of the period's last moment. */
    private function referenceMoment(ActivityPeriod $period): CarbonImmutable
    {
        $end = $period->ends_at->subSecond();

        return $end->lessThan(now()) ? $end : CarbonImmutable::now();
    }
}
