<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\ActivityPeriodService;
use App\Services\SalesReportService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Throwable;

final class SendSalesReport extends Command
{
    protected $signature = 'reports:sales {period=daily : daily or monthly} {--date= : Day YYYY-MM-DD or month YYYY-MM in Asia/Tashkent, defaults to the previous one}';

    protected $description = 'Send per-branch sales totals and a detailed workbook to the transfers Telegram group';

    public function handle(SalesReportService $reports): int
    {
        $period = (string) $this->argument('period');
        if (! in_array($period, ['daily', 'monthly'], true)) {
            $this->error('Period must be daily or monthly.');

            return self::FAILURE;
        }
        $selected = $this->option('date');
        $now = CarbonImmutable::now(ActivityPeriodService::TIMEZONE);
        if ($selected === null) {
            $date = $period === 'daily' ? $now->subDay() : $now->startOfMonth()->subMonthNoOverflow();
        } else {
            $format = $period === 'daily' ? 'Y-m-d' : 'Y-m';
            $date = CarbonImmutable::createFromFormat('!'.$format, (string) $selected, ActivityPeriodService::TIMEZONE);
            if ($date === false || $date->format($format) !== $selected) {
                $this->error('Use a valid date: '.($period === 'daily' ? 'YYYY-MM-DD' : 'YYYY-MM').'.');

                return self::FAILURE;
            }
        }
        try {
            $reports->send($period, $date);
            $this->info('Sales report sent.');

            return self::SUCCESS;
        } catch (Throwable $exception) {
            report($exception);
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
    }
}
