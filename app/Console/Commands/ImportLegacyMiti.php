<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Migration\MitiLegacyImporter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

final class ImportLegacyMiti extends Command
{
    protected $signature = 'miti:import-legacy
        {--dry-run : Run every step inside a transaction that is rolled back}
        {--only=* : Steps to run: content, assets, progress, overrides, subscribers, broadcasts, telegram-links}
        {--update-existing : Overwrite rows imported earlier (default: only add what is missing)}
        {--link-telegram : Also link legacy users.id_telegram owned by exactly one account}
        {--check-files : Check that every material file exists in Bunny Storage}
        {--assets-path= : Public directory of the legacy dashboard (holds sys/upfile/...)}
        {--assets-base-url= : Origin of the legacy dashboard, to download previews that are not on disk}';

    protected $description = 'Import legacy MITI content, progress, access overrides and bot subscribers (idempotent, read-only on the legacy side)';

    public function handle(): int
    {
        $steps = $this->option('only') ?: array_values(array_diff(MitiLegacyImporter::STEPS, ['telegram-links']));
        if ($this->option('link-telegram') && ! in_array('telegram-links', $steps, true)) {
            $steps[] = 'telegram-links';
        }
        $unknown = array_diff($steps, MitiLegacyImporter::STEPS);
        if ($unknown !== []) {
            $this->error('Unknown steps: '.implode(', ', $unknown));

            return self::FAILURE;
        }

        $logFile = storage_path('logs/miti-import-'.now()->format('Ymd-His').'.log');
        $importer = new MitiLegacyImporter(
            steps: array_values(array_intersect(MitiLegacyImporter::STEPS, $steps)),
            dryRun: (bool) $this->option('dry-run'),
            updateExisting: (bool) $this->option('update-existing'),
            checkFiles: (bool) $this->option('check-files'),
            assetsPath: $this->option('assets-path') ?: config('miti.legacy.assets_path'),
            assetsBaseUrl: $this->option('assets-base-url') ?: config('miti.legacy.assets_base_url'),
        );

        $report = $importer->run(function (string $line) use ($logFile): void {
            $this->line($line);
            File::append($logFile, '['.now()->toDateTimeString().'] '.$line.PHP_EOL);
        });

        $this->newLine();
        $this->info('Log: '.$logFile);
        $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }
}
