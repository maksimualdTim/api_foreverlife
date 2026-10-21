<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\OutboxService;
use Illuminate\Console\Command;

final class ProcessOutbox extends Command
{
    protected $signature = 'outbox:process';

    protected $description = 'Recover pending order, projection and settlement events';

    public function handle(OutboxService $outbox): int
    {
        $outbox->dispatchPending();

        return self::SUCCESS;
    }
}
