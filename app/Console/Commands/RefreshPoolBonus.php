<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\ActivityPeriodService;
use App\Services\ProjectionService;
use Illuminate\Console\Command;

final class RefreshPoolBonus extends Command
{
    protected $signature = 'bonuses:refresh-pool';

    protected $description = 'Refresh the expected pool bonus of the current period without paying wallets';

    public function handle(ActivityPeriodService $periods, ProjectionService $projections): int
    {
        $projections->refreshPool($periods->at());

        return self::SUCCESS;
    }
}
