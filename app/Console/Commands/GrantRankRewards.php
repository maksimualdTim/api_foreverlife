<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use App\Services\RankRewardService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Backfill: grants the travel and car bonuses missing for partners' current
 * ranks (legacy `GrantMissing…UpToRank`). New rank-ups are granted
 * automatically through the outbox; run this with --dry-run first.
 */
final class GrantRankRewards extends Command
{
    protected $signature = 'ranks:grant-rewards
        {--user= : Public ID of a single partner}
        {--dry-run : Only list the rewards that would be granted}';

    protected $description = 'Grant missing travel and car (auto) bonuses for partners\' current ranks';

    public function handle(RankRewardService $rewards): int
    {
        $users = User::query()->where('current_rank', '>=', 2)->orderBy('id');
        if ($this->option('user') !== null) {
            $users->where('public_id', (string) $this->option('user'));
        }
        $dryRun = (bool) $this->option('dry-run');
        $rows = [];
        foreach ($users->lazyById(200) as $user) {
            $granted = DB::transaction(fn (): array => $rewards->grant($user, -1, (int) $user->current_rank, $dryRun));
            foreach ($granted as $reward) {
                $rows[] = [$user->public_id, trim($user->first_name.' '.$user->last_name), $reward['type'], $reward['rank'], $reward['slot'], $reward['amount'], $reward['awarded_at']->toDateTimeString()];
            }
        }
        if ($rows !== []) {
            $this->table(['Partner', 'Name', 'Type', 'Rank', 'Slot', 'Amount', 'Awarded at'], $rows);
        }
        $this->info(sprintf('%s %d rewards.', $dryRun ? 'Would grant' : 'Granted', count($rows)));

        return self::SUCCESS;
    }
}
