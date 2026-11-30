<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\ActivityPeriodService;
use App\Services\BonusSettlementService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Throwable;

final class SettleBonuses extends Command
{
    protected $signature = 'bonuses:settle {--date= : Accrual date YYYY-MM-DD on the 1st, 8th, 16th or 24th; defaults to the latest one}';

    protected $description = 'Accrue the scheduled bonuses (step and invite on the 1st, 8th, 16th and 24th; gift on the 8th) and leave maintenance enabled for review';

    public function handle(BonusSettlementService $settlements): int
    {
        try {
            $selected = $this->option('date');
            if ($selected === null) {
                $runAt = $settlements->scheduledRunAt();
            } else {
                $date = CarbonImmutable::createFromFormat('!Y-m-d', (string) $selected, ActivityPeriodService::TIMEZONE);
                if ($date === false || $date->format('Y-m-d') !== $selected || ! in_array($date->day, BonusSettlementService::STEP_DAYS, true)) {
                    $this->error('Use a valid accrual date: YYYY-MM-01, -08, -16 or -24.');

                    return self::FAILURE;
                }
                $runAt = $date->utc();
            }
            $run = $settlements->settle($runAt);
            $this->info($run === null ? 'A settlement is already running.' : 'Settlement complete. Office remains locked for administrator review.');

            return self::SUCCESS;
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
    }
}
