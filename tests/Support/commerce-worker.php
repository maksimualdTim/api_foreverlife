<?php

declare(strict_types=1);

use App\Models\ActivityPeriod;
use App\Models\User;
use App\Services\BonusSettlementService;
use App\Services\OrderService;
use App\Services\ProjectionService;
use App\Services\Tree\PlacementService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$input = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
config(['database.default' => 'pgsql', 'database.connections.pgsql' => $input['connection'], 'cache.default' => 'array', 'queue.default' => 'sync',
    'services.telegram.bot_token' => 'test', 'services.telegram.transfers_chat_id' => '-123']);
DB::purge('pgsql');
Queue::fake();
Http::preventStrayRequests();
Http::fake(['https://api.telegram.org/bottest/sendMessage' => Http::response(['ok' => true])]);
CarbonImmutable::setTestNow(CarbonImmutable::parse($input['now']));
Carbon::setTestNow(CarbonImmutable::parse($input['now']));
if (! str_ends_with((string) DB::connection()->getDatabaseName(), '_test')) {
    throw new RuntimeException('Worker requires a dedicated test database.');
}
touch($input['barrier'].'.'.$input['worker']);
$deadline = microtime(true) + 10;
while (! is_file($input['barrier'])) {
    if (microtime(true) > $deadline) {
        throw new RuntimeException('Worker barrier timed out.');
    }
    usleep(1000);
}
try {
    $id = match ($input['action']) {
        'checkout' => app(OrderService::class)->checkout(User::findOrFail($input['user']), $input['data'])->id,
        'placement' => app(PlacementService::class)->place(User::findOrFail($input['user']), $input['partner'], $input['parent'], 'left')->id,
        'projection' => (function () use ($input): int {
            app(ProjectionService::class)->reconcile(ActivityPeriod::findOrFail($input['period']), [$input['user']]);

            return $input['user'];
        })(),
        'settlement' => app(BonusSettlementService::class)->settle(ActivityPeriod::findOrFail($input['period']))?->id,
    };
    echo json_encode(['status' => 'posted', 'id' => $id], JSON_THROW_ON_ERROR);
} catch (ValidationException $e) {
    echo json_encode(['status' => 'rejected', 'fields' => array_keys($e->errors())], JSON_THROW_ON_ERROR);
}
