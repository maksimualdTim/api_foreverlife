<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Migration\LegacyImporter;
use Illuminate\Console\Command;
use Throwable;

class ImportLegacy extends Command
{
    protected $signature = 'legacy:import {--gift-balances-only : Import gift opening balances for existing mapped users once}';

    protected $description =
        'Import users, sponsors, ranks, binary tree and volumes from legacy UZ database';

    public function handle(
        LegacyImporter $importer,
    ): int {
        if ($this->option('gift-balances-only')) {
            $report = $importer->importGiftBalances();
            $this->table(['Result', 'Users'], collect($report)->map(fn (int $count, string $key): array => [$key, $count])->values()->all());

            return self::SUCCESS;
        }
        $this->info('Starting legacy UZ and KZ import...');
        $this->newLine();

        try {
            $report = $importer->run(
                fn (string $message) => $this->line($message),
            );
        } catch (Throwable $e) {
            $this->newLine();

            $this->error('Legacy import failed:');
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->newLine();

        $this->info('Legacy import completed.');
        foreach ($report['markets'] as $market => $data) {
            foreach ($data['balances_for_review'] as $row) {
                $this->warn(sprintf('[%s] Legacy user %d: balance %s preserved and flagged for review.', $market, $row['legacy_user_id'], $row['balance']));
            }
            $hamkor = $data['hamkor'];
            $this->line(sprintf('[%s] Unpaid Hamkor bonus kept for the next accrual: %d partners, %s from wallets and %s for referrals not placed in the tree.',
                $market, $hamkor['partners'], $hamkor['wallet'], $hamkor['unplaced']));
            if ((float) $hamkor['skipped'] > 0) {
                $this->warn(sprintf('[%s] Hamkor bonus %s not imported: its sponsor or referral no longer exists.', $market, $hamkor['skipped']));
            }
        }

        $this->table(
            [
                'Metric',
                'Value',
            ],
            [
                [
                    'Users',
                    $report['users'],
                ],
                [
                    'Tree nodes',
                    $report['tree_nodes'],
                ],
                [
                    'Roots',
                    $report['roots'],
                ],
                [
                    'Total own upgrade volume',
                    $report['total_own_upgrade_volume'],
                ],
            ],
        );

        return self::SUCCESS;
    }
}
