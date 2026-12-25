<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\ActivityPeriod;
use App\Services\ActivityPeriodService;
use App\Services\ProjectionService;
use Illuminate\Console\Command;

final class RecalculateBonuses extends Command
{
    protected $signature = 'bonuses:recalculate {--period= : Period ID} {--user=* : Affected user IDs; omit for explicit full reconciliation}';

    protected $description = 'Reconcile authoritative PV and expected bonuses without paying wallets';

    public function handle(ActivityPeriodService $periods, ProjectionService $projections): int
    {
        $period = $this->option('period') === null ? $periods->at() : ActivityPeriod::findOrFail($this->option('period'));
        $users = array_map('intval', $this->option('user'));
        $projections->reconcile($period, $users === [] ? null : $users);
        if ($users === []) {
            $projections->refreshPool($period);
        }

        return self::SUCCESS;
    }
}
