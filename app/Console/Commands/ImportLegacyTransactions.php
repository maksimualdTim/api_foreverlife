<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Migration\LegacyTransactionImporter;
use Illuminate\Console\Command;
use Throwable;

final class ImportLegacyTransactions extends Command
{
    protected $signature = 'legacy:import-transactions
        {--market=ALL : ALL, UZ or KZ}
        {--chunk=1000 : Legacy rows per chunk}';

    protected $description =
        'Import UZ/KZ legacy transactions into ledger';

    public function handle(
        LegacyTransactionImporter $importer,
    ): int {
        $market = strtoupper(
            trim(
                (string)
                $this->option('market'),
            ),
        );

        $chunkSize = max(
            1,
            (int)
            $this->option('chunk'),
        );

        try {
            $report = $importer->run(
                logger: function (
                    string $message,
                ): void {
                    $this->line($message);
                },
                market: $market,
                chunkSize: $chunkSize,
            );
        } catch (Throwable $e) {
            $this->newLine();

            $this->error(
                'Legacy transaction import failed:',
            );

            $this->error(
                $e->getMessage(),
            );

            report($e);

            return self::FAILURE;
        }

        $this->newLine();

        $this->info(
            'Legacy transaction import completed.',
        );

        $this->table(
            [
                'Metric',
                'Count',
            ],
            [
                [
                    'Transactions',
                    $report[
                        'transactions_imported'
                    ],
                ],
                [
                    'Step bonus analytics',
                    $report[
                        'step_bonus_analytics'
                    ],
                ],
                [
                    'Not posted',
                    $report['not_posted'],
                ],
                [
                    'Unsupported',
                    $report['unsupported'],
                ],
                [
                    'Zero amount',
                    $report['zero_amount'],
                ],
                [
                    'Already imported',
                    $report[
                        'already_imported'
                    ],
                ],
            ],
        );

        return self::SUCCESS;
    }
}
