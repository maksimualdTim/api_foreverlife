<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Miti\VideoAdminService;
use Illuminate\Console\Command;

final class SyncMitiVideos extends Command
{
    protected $signature = 'miti:sync-videos';

    protected $description = 'Refresh the encoding status of MITI videos from Bunny Stream (fallback for missed webhooks)';

    public function handle(VideoAdminService $videos): int
    {
        if ((string) config('miti.bunny.stream.api_key') === '') {
            $this->warn('Bunny Stream is not configured; nothing to sync.');

            return self::SUCCESS;
        }
        $this->info(sprintf('Synced %d videos.', $videos->syncPending()));

        return self::SUCCESS;
    }
}
