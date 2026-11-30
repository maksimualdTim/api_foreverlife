<?php

declare(strict_types=1);

namespace Tests\Feature\Services\Wallet;

use App\Models\LedgerAccount;
use App\Models\User;
use App\Services\Wallet\TransferService;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class TransferConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    public function test_notification_job_waits_for_outer_commit_and_is_discarded_on_rollback(): void
    {
        config(['queue.default' => 'database', 'queue.connections.database.connection' => 'pgsql']);
        $sender = $this->partner();
        $receiver = $this->partner();
        $service = app(TransferService::class);
        $uuid = (string) Str::uuid();

        DB::beginTransaction();
        try {
            $service->transfer($sender, $receiver->id, '10.00', $uuid);
            $this->assertDatabaseCount('jobs', 0);
            $this->assertDatabaseCount('ledger_transactions', 1);
        } finally {
            DB::rollBack();
        }
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('ledger_transactions', 0);
        $this->assertSame('100.00', $sender->fresh()->balance);

        DB::beginTransaction();
        $service->transfer($sender->fresh(), $receiver->id, '10.00', $uuid);
        $this->assertDatabaseCount('jobs', 0);
        DB::commit();
        // The group transfer message and the recipient's personal bot message.
        $this->assertDatabaseCount('jobs', 2);
        $service->transfer($sender->fresh(), $receiver->id, '10.00', $uuid);
        $this->assertDatabaseCount('jobs', 2);
        $this->assertDatabaseCount('ledger_transactions', 1);
    }

    #[TestWith(['overspend'])]
    #[TestWith(['replay'])]
    #[TestWith(['opposite'])]
    public function test_parallel_transfers_preserve_balance_and_idempotency(string $scenario): void
    {
        $sender = $this->partner();
        $receiver = $this->partner();
        $uuid = (string) Str::uuid();
        $barrier = tempnam(sys_get_temp_dir(), 'transfer-test-');
        unlink($barrier);
        $workers = [];
        try {
            for ($i = 0; $i < 2; $i++) {
                $input = ['connection' => config('database.connections.pgsql'), 'barrier' => $barrier, 'worker' => $i,
                    'sender' => $scenario === 'opposite' && $i === 1 ? $receiver->id : $sender->id,
                    'receiver' => $scenario === 'opposite' && $i === 1 ? $sender->id : $receiver->id,
                    'amount' => '80.00', 'uuid' => $scenario === 'replay' ? $uuid : (string) Str::uuid()];
                $process = new Process([PHP_BINARY, base_path('tests/Support/transfer-worker.php')], base_path(), input: json_encode($input, JSON_THROW_ON_ERROR), timeout: 15);
                $process->start();
                $workers[] = $process;
            }
            $deadline = microtime(true) + 10;
            while (! is_file($barrier.'.0') || ! is_file($barrier.'.1')) {
                if (microtime(true) > $deadline) {
                    $this->fail('Workers did not reach the synchronization barrier.');
                }
                usleep(1000);
            }
            touch($barrier);
            $results = [];
            foreach ($workers as $worker) {
                $worker->wait();
                $this->assertTrue($worker->isSuccessful(), $worker->getErrorOutput());
                $results[] = json_decode($worker->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            }
            $this->assertDatabaseCount('ledger_transactions', $scenario === 'opposite' ? 2 : 1);
            $this->assertDatabaseCount('ledger_entries', $scenario === 'opposite' ? 4 : 2);
            $this->assertDatabaseCount('notifications', $scenario === 'opposite' ? 2 : 1);
            $this->assertSame('0.00', (string) DB::table('ledger_entries')->sum('amount'));
            $this->assertSame($scenario === 'opposite' ? '100.00' : '20.00', $sender->fresh()->balance);
            $this->assertSame($scenario === 'opposite' ? '100.00' : '180.00', $receiver->fresh()->balance);
            $statuses = array_column($results, 'status');
            $this->assertEqualsCanonicalizing($scenario === 'overspend' ? ['posted', 'rejected'] : ['posted', 'posted'], $statuses);
            if ($scenario === 'replay') {
                $this->assertSame($results[0]['transaction'], $results[1]['transaction']);
            }
        } finally {
            foreach ($workers as $worker) {
                if ($worker->isRunning()) {
                    $worker->stop();
                }
            }
            foreach ([$barrier, $barrier.'.0', $barrier.'.1'] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
    }

    private function partner(): User
    {
        $user = User::factory()->create(['balance' => '100.00']);
        LedgerAccount::create(['user_id' => $user->id, 'type' => 'user', 'asset_code' => 'BALANCE']);

        return $user;
    }
}
