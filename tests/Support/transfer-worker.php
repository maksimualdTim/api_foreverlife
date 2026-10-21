<?php

declare(strict_types=1);
use App\Models\User;
use App\Services\Wallet\TransferService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$input = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
config(['database.default' => 'pgsql', 'database.connections.pgsql' => $input['connection']]);
DB::purge('pgsql');
Queue::fake();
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
    $sender = User::findOrFail($input['sender']);
    $transaction = app(TransferService::class)->transfer($sender, $input['receiver'], $input['amount'], $input['uuid']);
    echo json_encode(['status' => 'posted', 'transaction' => $transaction->id], JSON_THROW_ON_ERROR);
} catch (ValidationException $e) {
    echo json_encode(['status' => 'rejected', 'fields' => array_keys($e->errors())], JSON_THROW_ON_ERROR);
}
