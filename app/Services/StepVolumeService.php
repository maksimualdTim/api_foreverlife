<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\PvEvent;
use App\Repositories\TreeRepository;
use Illuminate\Support\Facades\DB;

/**
 * Keeps the cumulative left and right volume counters the step (binary) bonus is paid from. Volume is credited only to
 * ancestors who have an active program at the moment it reaches them: when a partner buys or when the partner is placed in
 * the tree. Only purchases that give PV have events, see ProgramService::earnsPv(). The rank volume is built from the same
 * credits by ProjectionService.
 */
final class StepVolumeService
{
    public function __construct(private readonly TreeRepository $tree, private readonly ProgramService $programs) {}

    /**
     * Credits new purchases.
     *
     * @param  iterable<PvEvent>  $events
     */
    public function credit(iterable $events): void
    {
        DB::transaction(function () use ($events): void {
            DB::select("SELECT pg_advisory_xact_lock_shared(hashtextextended('tree-topology', 0))");
            foreach ($events as $event) {
                $ancestors = $this->tree->ancestorsOf([$event->user_id]);
                $active = $this->programs->activeAt(array_map(fn (object $row): int => (int) $row->ancestor_id, $ancestors), $event->occurred_at);
                $this->creditAncestors($event, array_filter($ancestors, fn (object $row): bool => isset($active[(int) $row->ancestor_id])));
            }
        });
    }

    /**
     * Passes earlier purchases of a newly placed partner and their branch on to the ancestors the branch has just got.
     * Members of the branch itself were already credited when those purchases happened.
     *
     * @param  iterable<PvEvent>  $events
     */
    public function creditPlacement(int $partnerId, iterable $events): void
    {
        DB::transaction(function () use ($partnerId, $events): void {
            DB::select("SELECT pg_advisory_xact_lock_shared(hashtextextended('tree-topology', 0))");
            $ancestors = $this->tree->ancestorsOf([$partnerId]);
            $active = $this->programs->activeAt(array_map(fn (object $row): int => (int) $row->ancestor_id, $ancestors), now());
            $receivers = array_filter($ancestors, fn (object $row): bool => isset($active[(int) $row->ancestor_id]));
            foreach ($events as $event) {
                $this->creditAncestors($event, $receivers);
            }
        });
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
