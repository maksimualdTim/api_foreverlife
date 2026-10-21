<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Migration\LegacyGeographyImporter;
use Illuminate\Console\Command;

final class ImportLegacyGeography extends Command
{
    protected $signature = 'legacy:import-geography';

    protected $description = 'Import regions and districts without overwriting administrator changes';

    public function handle(LegacyGeographyImporter $importer): int
    {
        $report = $importer->run();
        $this->info(sprintf('Imported %d regions and %d districts.', $report['regions'], $report['districts']));
        foreach ($report['skipped'] as $warning) {
            $this->warn($warning);
        }

        return self::SUCCESS;
    }
}
