<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Migration\LegacyReportImporter;
use Illuminate\Console\Command;
use Throwable;

final class ImportLegacyReports extends Command
{
    protected $signature = 'legacy:import-reports
        {--market=ALL : ALL, UZ or KZ}
        {--dry-run : Import inside a transaction and roll it back}';

    protected $description = 'Import legacy package orders with the activity of each user\'s last package, travel/car bonuses, received gifts, hamkor and step bonuses, card top-ups and turnover for admin reports';

    public function handle(LegacyReportImporter $importer): int
    {
        $market = strtoupper(trim((string) $this->option('market')));
        if (! in_array($market, ['ALL', 'UZ', 'KZ'], true)) {
            $this->error('Use --market=ALL, UZ or KZ.');

            return self::FAILURE;
        }
        try {
            $report = $importer->run($market === 'ALL' ? ['UZ', 'KZ'] : [$market], fn (string $message) => $this->line($message), (bool) $this->option('dry-run'));
        } catch (Throwable $exception) {
            $this->error('Legacy report import failed: '.$exception->getMessage());
            report($exception);

            return self::FAILURE;
        }
        $this->table(['Metric', 'Count'], collect($report)->map(fn (int $count, string $metric): array => [$metric, $count])->values()->all());
        $this->info($this->option('dry-run') ? 'Dry run: nothing was saved.' : 'Legacy report import completed.');

        return self::SUCCESS;
    }
}
