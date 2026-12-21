<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\BonusSettlement;
use App\Services\ActivityPeriodService;
use App\Services\Reports\PoolBonusReport;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Throwable;

final class SendPoolBonusReport extends Command
{
    protected $signature = 'reports:pool-bonus {--date= : Accrual date YYYY-MM-08 in Asia/Tashkent, defaults to the latest completed one}';

    protected $description = 'Send the pool bonus funds and a payout workbook of an accrual run on the 8th to the transfers Telegram group';

    public function handle(PoolBonusReport $reports): int
    {
        $selected = $this->option('date');
        $runs = BonusSettlement::with('period')->whereNotNull('completed_at')->whereHas('period')->whereExists(fn ($query) => $query->selectRaw('1')->from('pool_bonus_funds')
            ->whereColumn('pool_bonus_funds.bonus_settlement_id', 'bonus_settlements.id'));
        if ($selected !== null) {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', (string) $selected, ActivityPeriodService::TIMEZONE);
            if ($date === false || $date->format('Y-m-d') !== $selected || $date->day !== 8) {
                $this->error('Use a valid accrual date: YYYY-MM-08.');

                return self::FAILURE;
            }
            $runs->where('run_at', $date->utc());
        }
        $run = $runs->orderByDesc('run_at')->first();
        if ($run === null) {
            $this->error('No completed pool bonus accrual found.');

            return self::FAILURE;
        }
        try {
            $reports->send($run);
            $this->info('Pool bonus report sent.');

            return self::SUCCESS;
        } catch (Throwable $exception) {
            report($exception);
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
    }
}
