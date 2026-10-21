<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\ActivityPeriod;
use App\Services\ActivityPeriodService;
use App\Services\BonusSettlementService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Throwable;

final class SettleBonusPeriod extends Command
{
    protected $signature = 'bonuses:settle-period {--period= : Period ID or start date YYYY-MM-08}';

    protected $description = 'Settle a closed period and leave maintenance enabled for review';

    public function handle(ActivityPeriodService $periods, BonusSettlementService $settlements): int
    {
        try {
            $selected = $this->option('period');
            if ($selected === null) {
                $period = $periods->previous();
            } elseif (ctype_digit((string) $selected)) {
                $period = ActivityPeriod::findOrFail((int) $selected);
            } else {
                $date = CarbonImmutable::createFromFormat('!Y-m-d', (string) $selected, ActivityPeriodService::TIMEZONE);
                if ($date === false || $date->format('Y-m-d') !== $selected || $date->day !== 8) {
                    $this->error('Use a valid period start: YYYY-MM-08.');

                    return self::FAILURE;
                }
                $period = $periods->at($date);
            }
            $run = $settlements->settle($period);
            $this->info($run === null ? 'A settlement is already running.' : 'Settlement complete. Office remains locked for administrator review.');

            return self::SUCCESS;
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
    }
}
