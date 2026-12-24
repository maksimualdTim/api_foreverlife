<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\LegacyReportEntry;
use App\Models\Order;
use App\Models\Package;
use App\Models\PackageEntitlement;
use App\Models\PackageUpgradeRule;
use App\Models\PackageVariant;
use App\Models\RankReward;
use App\Models\Region;
use App\Models\User;
use App\Models\UserProgram;
use App\Services\Migration\LegacyReportImporter;
use App\Services\ProgramService;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CommerceFixtures;
use Tests\TestCase;

final class LegacyReportImportTest extends TestCase
{
    use CommerceFixtures;
    use LazilyRefreshDatabase;

    private User $buyer;

    private User $sponsor;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['legacy_uz', 'legacy_kz'] as $name) {
            config(["database.connections.$name" => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
            DB::purge($name);
            $db = DB::connection($name);
            $db->statement('CREATE TABLE bolimlarga (id INTEGER PRIMARY KEY, name TEXT)');
            $db->statement('CREATE TABLE za (id INTEGER PRIMARY KEY, tavarlar TEXT, package_variant_name TEXT, viloyat INTEGER, tuman INTEGER, com TEXT, `add` TEXT, `sum` TEXT, user INTEGER, ak INTEGER, hi INTEGER, time INTEGER)');
            $db->statement('CREATE TABLE order_package_variant_items (id INTEGER PRIMARY KEY, order_id INTEGER, product_name TEXT, product_code TEXT, qty INTEGER)');
            $db->statement('CREATE TABLE users (id INTEGER PRIMARY KEY, gift_received INTEGER NOT NULL DEFAULT 0, gifted_at TEXT)');
            $db->statement('CREATE TABLE sa (id INTEGER PRIMARY KEY, user TEXT, t TEXT, n TEXT, me TEXT, amount_usd TEXT, time INTEGER, is_traveled INTEGER, traveled_at TEXT)');
            $db->statement('CREATE TABLE st (id INTEGER PRIMARY KEY, user INTEGER, ank INTEGER, `sum` TEXT, ak INTEGER, name TEXT, text TEXT, time INTEGER)');
            $db->statement('CREATE TABLE summs (id INTEGER PRIMARY KEY, user INTEGER, `sum` REAL, odd_sum REAL, st INTEGER, ak INTEGER, description TEXT, time TEXT)');
            $db->statement('CREATE TABLE forever_plus_orders (id INTEGER PRIMARY KEY, user_id INTEGER, status TEXT, volume_included INTEGER, payment_source TEXT, subtotal TEXT, service_fee_total TEXT, created_at INTEGER)');
            $db->statement('CREATE TABLE forever_plus_volume_adjustments (id INTEGER PRIMARY KEY, user_id INTEGER, amount TEXT, reason TEXT, created_at INTEGER)');
            $db->statement('CREATE TABLE service_fee_log (id INTEGER PRIMARY KEY, user_id INTEGER, fee_amount TEXT, created_at INTEGER)');
            $db->table('bolimlarga')->insert([['id' => 1, 'name' => 'Start'], ['id' => 3, 'name' => 'Pro']]);
        }
        $this->buyer = User::factory()->create(['first_name' => 'Барно']);
        $this->sponsor = User::factory()->create();
        DB::table('legacy_user_mappings')->insert([
            ['market' => 'UZ', 'legacy_user_id' => 10, 'legacy_key' => 1010, 'user_id' => $this->buyer->id],
            ['market' => 'UZ', 'legacy_user_id' => 11, 'legacy_key' => 1011, 'user_id' => $this->sponsor->id],
        ]);
        $region = Region::factory()->create(['legacy_source' => 'legacy_uz', 'legacy_id' => 14]);

        $uz = DB::connection('legacy_uz');
        $uz->table('za')->insert([
            ['id' => 1, 'tavarlar' => '3', 'package_variant_name' => 'Pro Cosmetic', 'viloyat' => 14, 'tuman' => 0, 'com' => '', 'add' => '', 'sum' => '400', 'user' => 10, 'ak' => 1, 'hi' => 1, 'time' => 1735700000],
            ['id' => 2, 'tavarlar' => '3', 'package_variant_name' => '', 'viloyat' => 99, 'tuman' => 0, 'com' => '110100', 'add' => 'Фурката 3', 'sum' => '290', 'user' => 10, 'ak' => 0, 'hi' => 2, 'time' => 1738000000],
            ['id' => 3, 'tavarlar' => '1', 'package_variant_name' => '', 'viloyat' => 14, 'tuman' => 0, 'com' => '', 'add' => '', 'sum' => '110', 'user' => 404, 'ak' => 1, 'hi' => 1, 'time' => 1738000000],
            ['id' => 4, 'tavarlar' => '1', 'package_variant_name' => '', 'viloyat' => 14, 'tuman' => 0, 'com' => '', 'add' => '', 'sum' => '5', 'user' => 10, 'ak' => 1, 'hi' => 0, 'time' => 1738000000],
        ]);
        $uz->table('order_package_variant_items')->insert([['order_id' => 1, 'product_name' => 'AIRIA', 'product_code' => 'A1', 'qty' => 2], ['order_id' => 1, 'product_name' => 'Крем', 'product_code' => null, 'qty' => 1]]);
        $uz->table('sa')->insert([
            ['id' => 1, 'user' => '10', 't' => '3', 'n' => '1', 'me' => '1', 'amount_usd' => '500.00', 'time' => 1738000000, 'is_traveled' => 0, 'traveled_at' => null],
            ['id' => 2, 'user' => '10', 't' => '3', 'n' => '1', 'me' => '2', 'amount_usd' => '700.00', 'time' => 1738000000, 'is_traveled' => 1, 'traveled_at' => '2025-02-01 10:00:00'],
            ['id' => 3, 'user' => '11', 't' => '6', 'n' => '2', 'me' => '12000', 'amount_usd' => '700.00', 'time' => 1738000000, 'is_traveled' => 0, 'traveled_at' => null],
            ['id' => 4, 'user' => '11', 't' => '3', 'n' => '4', 'me' => '125', 'amount_usd' => '125.00', 'time' => 1738000000, 'is_traveled' => 0, 'traveled_at' => null],
        ]);
        $uz->table('st')->insert(['id' => 7, 'user' => 11, 'ank' => 10, 'sum' => '40.00', 'ak' => 0, 'name' => 'Бонус предоставлен', 'text' => 'Барно получил 10% бонус', 'time' => 1735700000]);
        $uz->table('summs')->insert([
            ['id' => 1, 'user' => 11, 'sum' => 13.2, 'odd_sum' => 0, 'st' => 4, 'ak' => 1, 'description' => null, 'time' => '1738000000'],
            ['id' => 2, 'user' => 10, 'sum' => 100, 'odd_sum' => 1210000, 'st' => 2, 'ak' => 1, 'description' => 'Payme', 'time' => '1738000000'],
            ['id' => 3, 'user' => 10, 'sum' => 50, 'odd_sum' => 0, 'st' => 2, 'ak' => 1, 'description' => 'Перевод', 'time' => '1738000000'],
        ]);
        $uz->table('forever_plus_orders')->insert([
            ['id' => 1, 'user_id' => 10, 'status' => 'delivered', 'volume_included' => 1, 'payment_source' => 'main', 'subtotal' => '30.00', 'service_fee_total' => '5.00', 'created_at' => 1738000000],
            ['id' => 2, 'user_id' => 10, 'status' => 'cancelled', 'volume_included' => 1, 'payment_source' => 'main', 'subtotal' => '99.00', 'service_fee_total' => '0', 'created_at' => 1738000000],
        ]);
        $uz->table('forever_plus_volume_adjustments')->insert(['id' => 1, 'user_id' => 10, 'amount' => '12.50', 'reason' => 'manual', 'created_at' => 1738000000]);
        $uz->table('service_fee_log')->insert(['id' => 1, 'user_id' => 0, 'fee_amount' => '80.00', 'created_at' => 1738000000]);
        $this->region = $region;
    }

    private Region $region;

    public function test_legacy_report_data_is_imported_once_and_kept_in_sync(): void
    {
        $report = app(LegacyReportImporter::class)->run();

        $this->assertSame(['orders' => 2, 'rank_rewards' => 3, 'invite' => 1, 'step' => 1, 'card_topup' => 1, 'turnover' => 3, 'unmapped' => 1], array_intersect_key($report, array_flip(['orders', 'rank_rewards', 'invite', 'step', 'card_topup', 'turnover', 'unmapped'])));
        $purchase = Order::where('legacy_id', 1)->with('items')->sole();
        $this->assertSame(['package_purchase', 'delivered', 'UZ', '400.00', '0.00', 3, $this->region->id, 'office_pickup', null], [$purchase->type, $purchase->status, $purchase->legacy_market, $purchase->total, $purchase->pv, $purchase->product_count, $purchase->region_id, $purchase->delivery_method, $purchase->activity_period_id]);
        $this->assertSame('2025-01-01 02:53:20', $purchase->created_at->utc()->format('Y-m-d H:i:s'));
        $this->assertSame('Pro / Pro Cosmetic', $purchase->items->sole()->name);
        $this->assertSame(3, $purchase->items->sole()->snapshot['legacy_package_id']);
        $upgrade = Order::where('legacy_id', 2)->sole();
        $this->assertSame(['package_upgrade', 'processing', null, 'delivery', 'Фурката 3', '110100'], [$upgrade->type, $upgrade->status, $upgrade->region_id, $upgrade->delivery_method, $upgrade->delivery_snapshot['address'], $upgrade->delivery_snapshot['postal_code']]);
        $this->assertDatabaseCount('pv_events', 0);
        $this->assertDatabaseCount('package_entitlements', 0);

        $this->assertSame([['travel', 2, 1, '500.00', false], ['travel', 2, 2, '700.00', true], ['auto', 5, 1, '12000.00', false]],
            RankReward::orderBy('legacy_id')->get()->map(fn (RankReward $reward): array => [$reward->type, $reward->rank, $reward->slot, $reward->amount, $reward->is_traveled])->all());
        $this->assertSame('2025-02-01 05:00:00', RankReward::where('legacy_id', 2)->value('traveled_at')->utc()->format('Y-m-d H:i:s'));

        $invite = LegacyReportEntry::where('kind', 'invite')->sole();
        $this->assertSame([$this->sponsor->id, $this->buyer->id, '40.00', false], [$invite->user_id, $invite->counterparty_user_id, $invite->amount, $invite->is_paid]);
        $this->assertSame('13.20', LegacyReportEntry::where('kind', 'step')->value('amount'));
        $this->assertSame('100.00', LegacyReportEntry::where('kind', 'card_topup')->value('amount'));
        $this->assertSame(['35.00', '12.50', '80.00'], LegacyReportEntry::where('kind', 'turnover')->orderBy('id')->pluck('amount')->all());

        // Re-run: nothing duplicated, delivered status and trips are synced, a trip marked in the new panel stays marked.
        DB::connection('legacy_uz')->table('za')->where('id', 2)->update(['ak' => 1]);
        RankReward::where('legacy_id', 1)->update(['is_traveled' => true, 'traveled_at' => now()]);
        DB::connection('legacy_uz')->table('sa')->where('id', 2)->update(['is_traveled' => 0]);
        $again = app(LegacyReportImporter::class)->run();
        $this->assertSame([0, 1, 0, 0], [$again['orders'], $again['orders_updated'], $again['rank_rewards'], $again['invite'] + $again['step'] + $again['turnover']]);
        $this->assertSame('delivered', $upgrade->fresh()->status);
        $this->assertTrue(RankReward::where('legacy_id', 1)->value('is_traveled'));
        $this->assertTrue(RankReward::where('legacy_id', 2)->value('is_traveled'));
        $this->assertDatabaseCount('orders', 2);
        $this->assertDatabaseCount('legacy_report_entries', 6);
    }

    #[DataProvider('lastPackages')]
    public function test_the_last_package_sets_the_activity(int $packageId, int $kind, string $program, string $expiresAt): void
    {
        $this->legacyOrder(50, $packageId, $kind, '2026-11-15 12:00:00');

        app(LegacyReportImporter::class)->run();

        $userProgram = UserProgram::where('user_id', $this->buyer->id)->sole();
        $this->assertSame([$program, '2026-11-15 12:00:00', $expiresAt], [$userProgram->program, $this->localTime($userProgram->activated_at), $this->localTime($userProgram->expires_at)]);
        $this->assertSame(Order::where('legacy_id', 50)->sole()->items->sole()->id, $userProgram->order_item_id);
        $programs = app(ProgramService::class);
        $this->assertSame($program, $programs->activeProgram($this->buyer->id, $userProgram->expires_at->subSecond())?->program);
        $this->assertNull($programs->activeProgram($this->buyer->id, $userProgram->expires_at));
    }

    /** @return array<string, array{int, int, string, string}> */
    public static function lastPackages(): array
    {
        return [
            'Start purchase' => [1, 1, 'A', '2027-02-15 12:00:00'],
            'Pro purchase' => [3, 1, 'B', '2027-09-15 12:00:00'],
            'Pro upgrade' => [3, 2, 'B', '2027-09-15 12:00:00'],
            'Elite upgrade' => [5, 2, 'C', '2028-05-15 12:00:00'],
        ];
    }

    public function test_a_rerun_moves_the_activity_to_a_newer_package_without_duplicates(): void
    {
        $this->assertSame(1, app(LegacyReportImporter::class)->run()['programs']);
        $again = app(LegacyReportImporter::class)->run();
        $this->assertSame([0, 0], [$again['programs'], $again['programs_updated']]);

        $this->legacyOrder(50, 5, 2, '2026-11-15 12:00:00');
        $upgraded = app(LegacyReportImporter::class)->run();

        $this->assertSame([0, 1], [$upgraded['programs'], $upgraded['programs_updated']]);
        $this->assertSame('C', UserProgram::where('user_id', $this->buyer->id)->sole()->program);
    }

    public function test_a_running_legacy_pro_can_be_upgraded_by_the_rules_opened_to_legacy_packages(): void
    {
        $this->legacyOrder(50, 3, 1, '2026-11-15 12:00:00');
        $this->travelTo(CarbonImmutable::parse('2026-12-23 12:00', 'Asia/Tashkent'));
        $this->assertSame(1, app(LegacyReportImporter::class)->run()['upgrade_entitlements']);
        $this->assertSame(0, app(LegacyReportImporter::class)->run()['upgrade_entitlements']);
        $entitlement = PackageEntitlement::sole();
        $this->assertSame(['2026-11-15 12:00:00', '2027-09-15 12:00:00'], [$this->localTime($entitlement->created_at), $this->localTime($entitlement->expires_at)]);

        $product = $this->product();
        $pro = PackageVariant::factory()->for(Package::factory()->state(['name' => 'Pro']))->create();
        $elite = PackageVariant::factory()->for(Package::factory()->state(['name' => 'Elite', 'program' => 'C', 'pv' => '500', 'activity_periods' => 15, 'prices' => ['UZ' => '400.00', 'KZ' => '400.00']]))->create();
        $rule = PackageUpgradeRule::factory()->create(['source_variant_id' => $pro->id, 'target_variant_id' => $elite->id]);
        $rule->products()->attach($product, ['quantity' => 1]);
        $this->buyer->forceFill(['balance' => '1000'])->save();
        $data = $this->checkoutData();
        $upgrade = ['type' => 'package_upgrade', 'upgrade_rule_id' => $rule->id, 'entitlement_id' => $entitlement->id];
        $url = '/api/v1/ru/packages/'.$elite->package->slug.'/upgrade';
        $this->actingAs($this->buyer)->getJson($url)->assertOk()->assertJsonCount(0, 'options');
        $this->postJson('/api/v1/ru/cart', $upgrade)->assertJsonValidationErrors('upgrade_rule_id');

        $rule->update(['allows_legacy' => true]);
        $response = $this->getJson($url)->assertOk()->assertJsonCount(1, 'options')->assertJsonPath('options.0.source', 'Pro')
            ->assertJsonPath('options.0.unitsTotal', '290.00')->assertJsonPath('options.0.points', '250.00');
        $this->assertStringNotContainsStringIgnoringCase('legacy', $response->getContent());
        $this->postJson('/api/v1/ru/cart', $upgrade)->assertSuccessful();
        $this->postJson('/api/v1/ru/checkout', $data)->assertSuccessful();

        $this->assertSame('710.00', $this->buyer->fresh()->balance);
        // Elite runs from the original Pro purchase.
        $this->assertSame('2028-02-15 12:00:00', $this->localTime(UserProgram::where('user_id', $this->buyer->id)->where('program', 'C')->sole()->expires_at));
        $this->assertDatabaseHas('pv_events', ['user_id' => $this->buyer->id, 'amount' => '250', 'is_upgrade' => true]);
        $this->getJson($url)->assertJsonCount(0, 'options');
        // Importing again neither repeats nor undoes the upgrade.
        $this->assertSame(0, app(LegacyReportImporter::class)->run()['upgrade_entitlements']);
        $this->assertSame('C', PackageEntitlement::sole()->program);
    }

    public function test_paying_for_elite_on_a_legacy_pro_charges_the_upgrade_price(): void
    {
        $this->legacyOrder(50, 3, 1, '2026-12-23 12:00:00');
        $this->travelTo(CarbonImmutable::parse('2026-12-24 12:00', 'Asia/Tashkent'));
        app(LegacyReportImporter::class)->run();
        $pro = PackageVariant::factory()->for(Package::factory()->state(['name' => 'Pro', 'pv' => '400', 'prices' => ['UZ' => '400.00', 'KZ' => '400.00']]))->create();
        $elite = PackageVariant::factory()->for(Package::factory()->state(['name' => 'Elite', 'program' => 'C', 'pv' => '500', 'activity_periods' => 15, 'prices' => ['UZ' => '500.00', 'KZ' => '500.00']]))->create();
        $elite->products()->attach($this->product(), ['quantity' => 1]);
        PackageUpgradeRule::factory()->create(['source_variant_id' => $pro->id, 'target_variant_id' => $elite->id, 'allows_legacy' => true])->products()->attach($this->product(), ['quantity' => 1]);
        $this->buyer->forceFill(['balance' => '1000'])->save();

        $this->actingAs($this->buyer)->postJson('/api/v1/ru/cart', ['type' => 'package_purchase', 'package_variant_id' => $elite->id])->assertSuccessful();
        $this->postJson('/api/v1/ru/checkout', $this->checkoutData())->assertSuccessful();

        $this->assertSame('900.00', $this->buyer->fresh()->balance);
        $this->assertDatabaseHas('orders', ['user_id' => $this->buyer->id, 'type' => 'package_upgrade', 'total' => '100', 'pv' => '100']);
    }

    public function test_importing_again_does_not_bring_back_a_legacy_elite_replaced_by_pro(): void
    {
        $this->legacyOrder(50, 5, 1, '2026-12-01 12:00:00');
        $this->travelTo(CarbonImmutable::parse('2026-12-24 12:00', 'Asia/Tashkent'));
        app(LegacyReportImporter::class)->run();
        $pro = PackageVariant::factory()->for(Package::factory()->state(['name' => 'Pro']))->create();
        $pro->products()->attach($this->product(), ['quantity' => 1]);
        $this->buyer->forceFill(['balance' => '1000'])->save();
        $this->actingAs($this->buyer)->postJson('/api/v1/ru/cart', ['type' => 'package_purchase', 'package_variant_id' => $pro->id])->assertSuccessful();
        $this->postJson('/api/v1/ru/checkout', $this->checkoutData())->assertSuccessful();

        $this->assertSame(0, app(LegacyReportImporter::class)->run()['programs_updated']);

        $this->assertSame('2026-12-24 12:00:00', $this->localTime(UserProgram::where('user_id', $this->buyer->id)->where('program', 'C')->sole()->expires_at));
    }

    public function test_a_legacy_upgrade_to_elite_or_an_expired_pro_leaves_nothing_to_upgrade(): void
    {
        $this->legacyOrder(50, 3, 1, '2026-11-15 12:00:00');
        $this->travelTo(CarbonImmutable::parse('2026-12-23 12:00', 'Asia/Tashkent'));
        app(LegacyReportImporter::class)->run();
        $this->assertDatabaseCount('package_entitlements', 1);

        $this->legacyOrder(51, 5, 2, '2026-12-20 12:00:00');
        app(LegacyReportImporter::class)->run();

        $this->assertDatabaseCount('package_entitlements', 0);
    }

    public function test_a_discontinued_last_package_grants_no_activity(): void
    {
        $this->legacyOrder(50, 2, 1, '2026-11-15 12:00:00');

        $report = app(LegacyReportImporter::class)->run();

        $this->assertSame([0, 1], [$report['programs'], $report['programs_skipped']]);
        $this->assertDatabaseCount('user_programs', 0);
    }

    public function test_received_gifts_are_imported_without_touching_marks_from_the_new_panel(): void
    {
        $withoutGift = User::factory()->create();
        $markedInPanel = User::factory()->create(['gift_received' => true, 'gifted_at' => '2026-12-10 09:00:00+00']);
        DB::table('legacy_user_mappings')->insert([
            ['market' => 'UZ', 'legacy_user_id' => 12, 'legacy_key' => 1012, 'user_id' => $withoutGift->id],
            ['market' => 'UZ', 'legacy_user_id' => 13, 'legacy_key' => 1013, 'user_id' => $markedInPanel->id],
        ]);
        DB::connection('legacy_uz')->table('users')->insert([
            ['id' => 10, 'gift_received' => 1, 'gifted_at' => '2026-12-01 15:30:00'],
            ['id' => 12, 'gift_received' => 0, 'gifted_at' => null],
            ['id' => 13, 'gift_received' => 1, 'gifted_at' => '2026-12-01 15:30:00'],
        ]);

        $this->assertSame(1, app(LegacyReportImporter::class)->run()['gifts']);
        $this->assertSame(0, app(LegacyReportImporter::class)->run()['gifts']);

        $this->buyer->refresh();
        $this->assertTrue($this->buyer->gift_received);
        $this->assertSame('2026-12-01 10:30:00', $this->buyer->gifted_at->utc()->format('Y-m-d H:i:s'));
        $this->assertFalse($withoutGift->fresh()->gift_received);
        $this->assertSame('2026-12-10 09:00:00', $markedInPanel->fresh()->gifted_at->utc()->format('Y-m-d H:i:s'));
    }

    private function legacyOrder(int $id, int $packageId, int $kind, string $localTime): void
    {
        DB::connection('legacy_uz')->table('za')->insert(['id' => $id, 'tavarlar' => (string) $packageId, 'package_variant_name' => '', 'viloyat' => 14, 'tuman' => 0, 'com' => '', 'add' => '',
            'sum' => '300', 'user' => 10, 'ak' => 1, 'hi' => $kind, 'time' => CarbonImmutable::parse($localTime, 'Asia/Tashkent')->getTimestamp()]);
    }

    private function localTime(DateTimeInterface $time): string
    {
        return CarbonImmutable::instance($time)->setTimezone('Asia/Tashkent')->format('Y-m-d H:i:s');
    }

    public function test_a_dry_run_saves_nothing(): void
    {
        $this->artisan('legacy:import-reports', ['--market' => 'UZ', '--dry-run' => true])->expectsOutputToContain('Dry run: nothing was saved.')->assertSuccessful();
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('user_programs', 0);
        $this->assertDatabaseCount('rank_rewards', 0);
        $this->assertDatabaseCount('legacy_report_entries', 0);
        $this->artisan('legacy:import-reports', ['--market' => 'XX'])->assertFailed();
    }
}
