<?php

declare(strict_types=1);

namespace Tests\Feature\Services\Migration;

use App\Models\User;
use App\Services\Migration\LegacyTransactionImporter;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\Support\LegacyFixtures;
use Tests\TestCase;

class LegacyTransactionImporterTest extends TestCase
{
    use LazilyRefreshDatabase;
    use LegacyFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->configureLegacyFixtures();
    }

    public function test_import_preserves_each_source_row_and_market_balances_without_pairing_or_double_counting(): void
    {
        $uz = $this->mappedUser('UZ');
        $kz = $this->mappedUser('KZ');
        $this->legacyUser('UZ');
        $this->legacyUser('KZ');
        $this->legacyTransaction('UZ', ['st' => 1, 'cp_tenant' => 'KZ', 'cp_user_id' => 1]);
        $this->legacyTransaction('KZ', ['cp_tenant' => 'UZ', 'cp_user_id' => 1]);
        $this->legacyTransaction('UZ', ['id' => 2, 'st' => 4, 'sum' => '999']);
        $this->legacyTransaction('UZ', ['id' => 3, 'ak' => 0]);
        $this->legacyTransaction('UZ', ['id' => 4, 'st' => 9]);
        $this->legacyTransaction('UZ', ['id' => 5, 'sum' => '0']);
        $service = app(LegacyTransactionImporter::class);
        $report = $service->run(chunkSize: 2);
        $this->assertSame(2, $report['transactions_imported']);
        $this->assertSame(1, $report['step_bonus_analytics']);
        $this->assertSame(1, $report['not_posted']);
        $this->assertSame(1, $report['unsupported']);
        $this->assertSame(1, $report['zero_amount']);
        $this->assertDatabaseCount('ledger_transactions', 2);
        $this->assertDatabaseCount('ledger_entries', 4);
        $this->assertDatabaseCount('legacy_ledger_imports', 6);
        $this->assertSame('45.67', $uz->fresh()->balance);
        $this->assertSame('45.67', $kz->fresh()->balance);
        $this->assertDatabaseHas('ledger_entries', ['counterparty_user_id' => $kz->id, 'counterparty_tenant' => 'KZ', 'amount' => '-12.34']);
        foreach (DB::table('ledger_entries')->select('transaction_id')->selectRaw('SUM(amount) AS total')->groupBy('transaction_id')->get() as $row) {
            $this->assertSame('0.00', $row->total);
        }
        $replay = $service->run(chunkSize: 1);
        $this->assertSame(6, $replay['already_imported']);
        $this->assertSame(0, $replay['transactions_imported']);
        $this->assertDatabaseCount('ledger_entries', 4);
    }

    #[TestWith(['missing_owner'])]
    #[TestWith(['negative'])]
    public function test_invalid_row_rolls_back_the_entire_chunk(string $condition): void
    {
        $this->mappedUser('UZ');
        $this->legacyUser('UZ');
        $this->legacyTransaction('UZ');
        $this->legacyTransaction('UZ', array_replace(['id' => 2], $condition === 'negative' ? ['sum' => '-1'] : ['user' => 999]));
        try {
            app(LegacyTransactionImporter::class)->run(market: 'UZ');
            $this->fail('Invalid chunk was accepted.');
        } catch (RuntimeException) {
            $this->assertDatabaseCount('ledger_transactions', 0);
            $this->assertDatabaseCount('ledger_entries', 0);
            $this->assertDatabaseCount('legacy_ledger_imports', 0);
        }
    }

    public function test_unresolved_cross_market_reference_is_kept_as_external_and_not_guessed_from_matching_local_ids(): void
    {
        $this->mappedUser('UZ');
        $this->legacyUser('UZ');
        $this->legacyTransaction('UZ', ['ank' => 1, 'cp_tenant' => 'KZ', 'cp_user_id' => 1, 'cp_name_cached' => 'Historical name']);
        app(LegacyTransactionImporter::class)->run(market: 'UZ');
        $this->assertDatabaseHas('ledger_entries', ['counterparty_type' => 'external', 'counterparty_user_id' => null, 'counterparty_tenant' => 'KZ', 'counterparty_name' => 'Historical name']);
    }

    public function test_persistence_failure_rolls_back_prior_rows_in_the_same_chunk(): void
    {
        $user = $this->mappedUser('UZ');
        $this->legacyUser('UZ');
        $this->legacyTransaction('UZ');
        $this->legacyTransaction('UZ', ['id' => 2, 'sum' => '24.68']);
        DB::statement('ALTER TABLE ledger_entries ADD CONSTRAINT import_test_failure CHECK (ABS(amount) <> 24.68)');
        try {
            app(LegacyTransactionImporter::class)->run(market: 'UZ', chunkSize: 2);
            $this->fail('Persistence failure did not interrupt the import.');
        } catch (QueryException) {
            $this->assertDatabaseCount('ledger_transactions', 0);
            $this->assertDatabaseCount('ledger_entries', 0);
            $this->assertDatabaseCount('legacy_ledger_imports', 0);
            $this->assertSame('45.67', $user->fresh()->balance);
        } finally {
            DB::statement('ALTER TABLE ledger_entries DROP CONSTRAINT import_test_failure');
        }
    }

    public function test_resume_skips_completed_chunks_after_a_later_chunk_fails(): void
    {
        $this->mappedUser('UZ');
        $this->legacyUser('UZ');
        $this->legacyTransaction('UZ');
        $this->legacyTransaction('UZ', ['id' => 2, 'sum' => '-1']);
        $service = app(LegacyTransactionImporter::class);
        try {
            $service->run(market: 'UZ', chunkSize: 1);
            $this->fail('Invalid later chunk was accepted.');
        } catch (RuntimeException) {
            $this->assertDatabaseCount('ledger_transactions', 1);
            $this->assertDatabaseCount('ledger_entries', 2);
            $this->assertDatabaseCount('legacy_ledger_imports', 1);
        }
        DB::connection('legacy_uz')->table('summs')->where('id', 2)->update(['sum' => '2.50']);
        $report = $service->run(market: 'UZ', chunkSize: 1);
        $this->assertSame(1, $report['already_imported']);
        $this->assertSame(1, $report['transactions_imported']);
        $this->assertDatabaseCount('ledger_transactions', 2);
        $this->assertDatabaseCount('ledger_entries', 4);
        $this->assertDatabaseCount('legacy_ledger_imports', 2);
    }

    private function mappedUser(string $market): User
    {
        $user = User::factory()->create(['market' => $market, 'balance' => '45.67']);
        DB::table('legacy_user_mappings')->insert(['market' => $market, 'legacy_user_id' => 1, 'legacy_key' => 100, 'user_id' => $user->id]);

        return $user;
    }
}
