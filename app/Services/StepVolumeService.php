<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\PvEvent;
use App\Models\UserProgram;
use App\Repositories\TreeRepository;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Keeps the cumulative left and right volume counters the step (binary) bonus is paid from. Volume is credited only to
 * ancestors who have an active program at the moment it reaches them: when an active partner buys, when a purchase
 * activates a partner (together with the purchases they made while inactive), or when the partner is placed in the tree.
 * Purchases of a partner who has not become active give nobody any volume. The rank volume is built from the same credits
 * by ProjectionService.
 */
final class StepVolumeService
{
    public function __construct(private readonly TreeRepository $tree, private readonly ProgramService $programs) {}

    /**
     * Credits new purchases. Must run after the programs they activate were recorded.
     *
     * @param  iterable<PvEvent>  $events
     */
    public function credit(iterable $events): void
    {
        DB::transaction(function () use ($events): void {
            DB::select("SELECT pg_advisory_xact_lock_shared(hashtextextended('tree-topology', 0))");
            foreach ($events as $event) {
                if ($this->programs->activeProgram($event->user_id, $event->occurred_at) === null) {
                    continue;
                }
                $ancestors = $this->tree->ancestorsOf([$event->user_id]);
                $active = $this->programs->activeAt(array_map(fn (object $row): int => (int) $row->ancestor_id, $ancestors), $event->occurred_at);
                $receivers = array_filter($ancestors, fn (object $row): bool => isset($active[(int) $row->ancestor_id]));
                foreach ($this->heldUntil($event)->push($event)->unique('id') as $purchase) {
                    $this->creditAncestors($purchase, $receivers);
                }
            }
        });
    }

    /**
     * Passes earlier purchases of a newly placed partner and their branch on to the ancestors the branch has just got.
     * Members of the branch itself were already credited when those purchases happened. Purchases of members who are
     * still inactive wait for their activation.
     *
     * @param  iterable<PvEvent>  $events
     */
    public function creditPlacement(int $partnerId, iterable $events): void
    {
        DB::transaction(function () use ($partnerId, $events): void {
            DB::select("SELECT pg_advisory_xact_lock_shared(hashtextextended('tree-topology', 0))");
            $ancestors = $this->tree->ancestorsOf([$partnerId]);
            $now = ProgramService::utc(now());
            $active = $this->programs->activeAt(array_map(fn (object $row): int => (int) $row->ancestor_id, $ancestors), $now);
            $receivers = array_filter($ancestors, fn (object $row): bool => isset($active[(int) $row->ancestor_id]));
            $counted = PvEvent::whereKey(collect($events)->pluck('id')->all())->whereExists(fn (Builder $query) => $this->coveringProgram($query)->where('p.activated_at', '<=', $now))->orderBy('id')->get();
            foreach ($counted as $event) {
                $this->creditAncestors($event, $receivers);
            }
        });
    }

    /**
     * Purchases made while the partner was inactive that wait for this one, if it is the purchase that activated them.
     *
     * @return Collection<int, PvEvent>
     */
    private function heldUntil(PvEvent $event): Collection
    {
        $at = ProgramService::utc($event->occurred_at);
        if (! UserProgram::where('user_id', $event->user_id)->where('activated_at', $at)->exists()) {
            return new Collection;
        }

        return PvEvent::where('user_id', $event->user_id)->where('occurred_at', '<=', $at)
            ->whereNotExists(fn (Builder $query) => $this->coveringProgram($query)->where('p.activated_at', '<', $at))->orderBy('id')->get();
    }

    /** Programs a purchase counts under: running at the purchase or activated after it. */
    private function coveringProgram(Builder $query): Builder
    {
        return $query->selectRaw('1')->from('user_programs as p')->whereColumn('p.user_id', 'pv_events.user_id')->whereColumn('p.expires_at', '>', 'pv_events.occurred_at');
    }

    /** @param array<object{ancestor_id: int, side: string}> $receivers */
    private function creditAncestors(PvEvent $event, array $receivers): void
    {
        foreach ($receivers as $ancestor) {
            $credited = DB::table('step_volume_credits')->insertOrIgnore(['pv_event_id' => $event->id, 'user_id' => $ancestor->ancestor_id,
                'side' => $ancestor->side, 'amount' => (string) $event->amount, 'created_at' => now()]);
            if ($credited === 0) {
                continue;
            }
            DB::table('binary_tree_volumes')->insertOrIgnore(['user_id' => $ancestor->ancestor_id, 'updated_at' => now()]);
            $column = $ancestor->side === 'left' ? 'step_left_volume' : 'step_right_volume';
            DB::update("UPDATE binary_tree_volumes SET {$column} = {$column} + CAST(? AS NUMERIC), updated_at = ? WHERE user_id = ?", [(string) $event->amount, now(), $ancestor->ancestor_id]);
        }
    }
}
