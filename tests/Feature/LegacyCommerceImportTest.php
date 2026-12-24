<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\UserStatus;
use App\Models\User;
use App\Services\Migration\LegacyGeographyImporter;
use App\Services\Migration\LegacyImporter;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Tests\Support\LegacyFixtures;
use Tests\TestCase;

final class LegacyCommerceImportTest extends TestCase
{
    use DatabaseMigrations;
    use LegacyFixtures;

    public function test_opening_gift_import_is_exact_idempotent_and_does_not_overwrite_existing_financial_activity(): void
    {
        $this->configureLegacyFixtures();
        $this->legacyUser('UZ', ['gift_balance' => '12.34']);
        $this->legacyUser('KZ', ['gift_balance' => '0']);
        $user = User::factory()->create(['balance' => '-25', 'balance_review_required' => true]);
        DB::table('legacy_user_mappings')->insert(['market' => 'UZ', 'legacy_user_id' => 1, 'legacy_key' => 100, 'user_id' => $user->id, 'created_at' => now()]);
        $report = app(LegacyImporter::class)->importGiftBalances();
        $this->assertSame(1, $report['imported']);
        $this->assertSame('12.34', $user->fresh()->gift_balance);
        $this->assertSame('-25.00', $user->fresh()->balance);
        DB::connection('legacy_uz')->table('users')->where('id', 1)->update(['gift_balance' => '99.99']);
        $repeated = app(LegacyImporter::class)->importGiftBalances();
        $this->assertSame(1, $repeated['already_imported']);
        $this->assertSame('12.34', $user->fresh()->gift_balance);
        $this->assertTrue($user->fresh()->balance_review_required);
        $this->assertDatabaseCount('ledger_transactions', 1);
        $other = User::factory()->create(['gift_balance' => '8']);
        $this->legacyUser('UZ', ['id' => 2, 'key' => 101, 'login' => '998901234568', 'gift_balance' => '10']);
        DB::table('legacy_user_mappings')->insert(['market' => 'UZ', 'legacy_user_id' => 2, 'legacy_key' => 101, 'user_id' => $other->id, 'created_at' => now()]);
        $conflict = app(LegacyImporter::class)->importGiftBalances();
        $this->assertSame(1, $conflict['needs_review']);
        $this->assertSame('8.00', $other->fresh()->gift_balance);
        $this->assertTrue($other->fresh()->balance_review_required);
    }

    public function test_full_legacy_import_preserves_negative_regular_balance_and_imports_gift_ledger_once(): void
    {
        $this->configureLegacyFixtures();
        $this->legacyUser('UZ', ['sum' => '-12.34', 'gift_balance' => '5.67']);
        $this->legacyUser('KZ');
        $report = app(LegacyImporter::class)->run();
        $user = User::where('market', 'UZ')->sole();
        $this->assertSame('-12.34', $user->balance);
        $this->assertSame('5.67', $user->gift_balance);
        $this->assertTrue($user->balance_review_required);
        $this->assertCount(1, $report['markets']['UZ']['balances_for_review']);
        $this->assertDatabaseHas('ledger_accounts', ['user_id' => $user->id, 'asset_code' => 'GIFT_BALANCE']);
        $this->assertSame(1, app(LegacyImporter::class)->importGiftBalances()['already_imported']);
        $this->assertDatabaseCount('ledger_transactions', 1);
    }

    public function test_the_import_keeps_the_hamkor_bonus_the_legacy_system_has_not_paid_out(): void
    {
        $this->configureLegacyFixtures();
        $this->legacyUser('UZ', ['wallet' => '51']);
        foreach ([2 => '101', 3 => '102'] as $id => $key) {
            $this->legacyUser('UZ', ['id' => $id, 'key' => $key, 'login' => '99890123450'.$id, 'ref' => '100']);
        }
        // The same legacy IDs in the other country belong to other people.
        $this->legacyUser('KZ', ['login' => '77011234567', 'wallet' => '40']);
        $bonus = ['user' => 1, 'nimaga' => 13, 'name' => 'Бонус предоставлен', 'time' => '1700000000'];
        DB::connection('legacy_uz')->table('st')->insert([
            // Already in the wallet; waiting for the referral's placement; the referral no longer exists; not a Hamkor bonus.
            ['id' => 7, 'ank' => 2, 'ak' => 1, 'sum' => '51', ...$bonus],
            ['id' => 8, 'ank' => 3, 'ak' => 5, 'sum' => '11.00', ...$bonus],
            ['id' => 9, 'ank' => 99, 'ak' => 5, 'sum' => '11', ...$bonus],
            ['id' => 10, 'ank' => 3, 'ak' => 5, 'sum' => '500', ...$bonus, 'nimaga' => 9],
        ]);

        $report = app(LegacyImporter::class)->run();

        $this->assertSame(['partners' => 1, 'wallet' => '51.00', 'unplaced' => '11.00', 'skipped' => '11.00'], $report['markets']['UZ']['hamkor']);
        $this->assertSame(['partners' => 1, 'wallet' => '40.00', 'unplaced' => '0.00', 'skipped' => '0.00'], $report['markets']['KZ']['hamkor']);
        $uz = User::where('market', 'UZ')->where('public_id', '100')->sole();
        $kz = User::where('market', 'KZ')->sole();
        $this->assertDatabaseCount('legacy_hamkor_balances', 3);
        $this->assertDatabaseHas('legacy_hamkor_balances', ['user_id' => $uz->id, 'market' => 'UZ', 'source' => 'users', 'legacy_id' => 1, 'amount' => '51.00', 'bonus_settlement_id' => null]);
        $this->assertDatabaseHas('legacy_hamkor_balances', ['user_id' => $uz->id, 'market' => 'UZ', 'source' => 'st', 'legacy_id' => 8, 'amount' => '11.00', 'bonus_settlement_id' => null]);
        $this->assertDatabaseHas('legacy_hamkor_balances', ['user_id' => $kz->id, 'market' => 'KZ', 'source' => 'users', 'legacy_id' => 1, 'amount' => '40.00', 'bonus_settlement_id' => null]);
        // The money is paid by the accrual run, not by the import.
        $this->assertSame('0.00', $uz->balance);
    }

    public function test_a_partner_banned_in_the_legacy_system_stays_banned_until_an_admin_unbans_them(): void
    {
        $this->configureLegacyFixtures();
        $this->legacyUser('UZ', ['ban' => 2]);
        $this->legacyUser('KZ', ['key' => '200', 'login' => '77011234567']);
        app(LegacyImporter::class)->run();
        $banned = User::where('market', 'UZ')->sole();
        $this->assertNotNull($banned->banned_at);
        $this->assertSame(UserStatus::Blocked, $banned->status);
        $this->assertNull(User::where('market', 'KZ')->sole()->banned_at);

        $this->actingAs(User::factory()->create(['role' => 'admin']))->deleteJson('/api/v1/admin/users/'.$banned->public_id.'/ban')->assertOk();

        $this->assertSame([null, UserStatus::Active], [$banned->fresh()->banned_at, $banned->fresh()->status]);
    }

    public function test_geography_preserves_source_ids_country_links_and_admin_edits_on_repeated_import(): void
    {
        $this->configureLegacyFixtures();
        foreach (['legacy_uz', 'legacy_kz'] as $source) {
            $db = DB::connection($source);
            $db->statement('CREATE TABLE viloyat (id INTEGER PRIMARY KEY,country TEXT,name TEXT)');
            $db->statement('CREATE TABLE tuman (id INTEGER PRIMARY KEY,country TEXT,name TEXT,viloyat INTEGER)');
            $db->table('viloyat')->insert([['id' => 1, 'country' => 'UZ', 'name' => 'Tashkent'], ['id' => 2, 'country' => 'KZ', 'name' => 'Almaty']]);
            $db->table('tuman')->insert([['id' => 1, 'country' => 'UZ', 'name' => 'District', 'viloyat' => 1], ['id' => 2, 'country' => 'KZ', 'name' => 'District', 'viloyat' => 2], ['id' => 3, 'country' => 'KZ', 'name' => 'Broken', 'viloyat' => 1]]);
        }
        $report = app(LegacyGeographyImporter::class)->run();
        $this->assertSame(2, $report['regions']);
        $this->assertSame(2, $report['districts']);
        $this->assertCount(2, $report['skipped']);
        DB::table('regions')->where('legacy_source', 'legacy_uz')->where('legacy_id', 1)->update(['name' => 'Administrator edit']);
        $this->assertSame(0, app(LegacyGeographyImporter::class)->run()['regions']);
        $this->assertDatabaseHas('regions', ['legacy_source' => 'legacy_uz', 'legacy_id' => 1, 'name' => 'Administrator edit']);
    }
}
