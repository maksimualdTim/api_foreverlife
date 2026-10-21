<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\District;
use App\Models\Order;
use App\Models\Region;
use App\Models\User;
use App\Services\Migration\LegacyGeographyImporter;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\LegacyFixtures;
use Tests\TestCase;

final class GeographyTest extends TestCase
{
    use LazilyRefreshDatabase;
    use LegacyFixtures;

    private function region(string $country, string $name): int
    {
        return DB::table('regions')->insertGetId(['country' => $country, 'name' => $name, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function district(int $regionId, string $country, string $name): int
    {
        return DB::table('districts')->insertGetId(['region_id' => $regionId, 'country' => $country, 'name' => $name, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_merge_migration_combines_duplicates_fixes_countries_and_typos_and_moves_every_reference(): void
    {
        $migration = require database_path('migrations/2026_10_16_202343_merge_duplicate_regions_and_districts.php');
        $migration->down();
        $andijan = $this->region('UZ', 'Andijon viloyati');
        $andijanCopy = $this->region('UZ', ' andijon  VILOYATI ');
        $asaka = $this->district($andijan, 'UZ', 'Asaka');
        $asakaCopy = $this->district($andijanCopy, 'UZ', 'Asaka');
        $shahrixon = $this->district($andijanCopy, 'UZ', 'Shahrixon');
        $abaiInUzbekistan = $this->region('UZ', 'Абайская область (центр: Семей)');
        $semeyInUzbekistan = $this->district($abaiInUzbekistan, 'UZ', 'Семей');
        $abai = $this->region('KZ', 'Абайская область (центр: Семей)');
        $akmola = $this->region('UZ', 'Акмолинская область (центр: Кокшетау)');
        $namangan = $this->region('UZ', 'Namangan viloyatii');
        $bukhara = $this->region('UZ', 'Buxoro viloyat');
        $sameNameInKazakhstan = $this->region('KZ', 'Andijon viloyati');
        $order = Order::factory()->create(['region_id' => $andijanCopy, 'district_id' => $asakaCopy, 'delivery_method' => 'delivery']);
        $kazakhOrder = Order::factory()->create(['region_id' => $abaiInUzbekistan, 'district_id' => $semeyInUzbekistan, 'delivery_method' => 'delivery']);

        $migration->up();

        $this->assertDatabaseMissing('regions', ['id' => $andijanCopy]);
        $this->assertDatabaseMissing('districts', ['id' => $asakaCopy]);
        $this->assertDatabaseHas('districts', ['id' => $shahrixon, 'region_id' => $andijan]);
        $this->assertSame([$andijan, $asaka], [$order->fresh()->region_id, $order->fresh()->district_id]);
        $abaiRegion = Region::query()->where('name', 'Абайская область (центр: Семей)')->sole();
        $this->assertSame(['KZ', min($abai, $abaiInUzbekistan)], [$abaiRegion->country, $abaiRegion->id]);
        $this->assertDatabaseHas('districts', ['id' => $semeyInUzbekistan, 'region_id' => $abaiRegion->id, 'country' => 'KZ']);
        $this->assertSame($abaiRegion->id, $kazakhOrder->fresh()->region_id);
        $this->assertDatabaseHas('regions', ['id' => $akmola, 'country' => 'KZ']);
        $this->assertDatabaseHas('regions', ['id' => $namangan, 'name' => 'Namangan viloyati']);
        $this->assertDatabaseHas('regions', ['id' => $bukhara, 'name' => 'Buxoro viloyati']);
        $this->assertDatabaseHas('regions', ['id' => $sameNameInKazakhstan, 'country' => 'KZ']);

        $this->expectException(QueryException::class);
        $this->region('UZ', 'ANDIJON VILOYATI');
    }

    public function test_district_names_are_unique_within_a_region(): void
    {
        $region = Region::factory()->create();
        District::factory()->for($region)->create(['name' => 'Chilonzor']);

        $this->expectException(QueryException::class);
        $this->district($region->id, 'UZ', 'chilonzor');
    }

    public function test_admin_cannot_create_or_rename_into_duplicate_regions_or_districts(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $region = Region::factory()->create(['name' => 'Toshkent viloyati']);
        $other = Region::factory()->create(['name' => 'Sirdaryo viloyati']);
        District::factory()->for($region)->create(['name' => 'Chirchiq']);
        $district = District::factory()->for($region)->create(['name' => 'Angren']);

        $this->actingAs($admin)->postJson('/api/v1/admin/regions', ['country' => 'UZ', 'name' => '  toshkent   Viloyati '])->assertJsonValidationErrors(['name' => __('commerce.regionDuplicate')]);
        $this->postJson('/api/v1/admin/regions', ['country' => 'KZ', 'name' => 'Toshkent viloyati'])->assertSuccessful();
        $this->patchJson('/api/v1/admin/regions/'.$other->id, ['name' => 'Toshkent viloyati'])->assertJsonValidationErrors('name');
        $this->patchJson('/api/v1/admin/regions/'.$region->id, ['name' => 'Toshkent viloyati'])->assertSuccessful();
        $this->postJson('/api/v1/admin/districts', ['region_id' => $region->id, 'name' => 'CHIRCHIQ'])->assertJsonValidationErrors(['name' => __('commerce.districtDuplicate')]);
        $this->postJson('/api/v1/admin/districts', ['region_id' => $other->id, 'name' => 'Chirchiq'])->assertSuccessful();
        $this->patchJson('/api/v1/admin/districts/'.$district->id, ['name' => 'chirchiq'])->assertJsonValidationErrors('name');

        $this->assertSame(2, Region::query()->where('country', 'UZ')->count());
        $this->assertSame(2, District::query()->where('region_id', $region->id)->count());
    }

    public function test_regions_used_by_orders_cannot_be_deleted_but_unused_ones_can(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $ordered = Region::factory()->create();
        Order::factory()->create(['region_id' => $ordered->id]);
        $unused = Region::factory()->create();

        $this->actingAs($admin)->deleteJson('/api/v1/admin/regions/'.$ordered->id)->assertJsonValidationErrors('geography');
        $this->deleteJson('/api/v1/admin/regions/'.$unused->id)->assertSuccessful();

        $this->assertModelExists($ordered);
        $this->assertModelMissing($unused);
    }

    public function test_checkout_lists_districts_of_one_region_of_the_buyer_country(): void
    {
        $user = User::factory()->create(['phone' => '+998 90 123 45 67']);
        $region = Region::factory()->create(['country' => 'UZ']);
        District::factory()->for($region)->create(['name' => 'Yunusobod']);
        District::factory()->for($region)->create(['name' => 'Chilonzor']);
        District::factory()->for(Region::factory()->state(['country' => 'UZ']))->create(['name' => 'Elsewhere']);
        $kazakhRegion = Region::factory()->create(['country' => 'KZ']);

        $this->getJson('/api/v1/ru/checkout/regions/'.$region->id.'/districts')->assertUnauthorized();
        $this->actingAs($user)->getJson('/api/v1/ru/checkout/regions/'.$region->id.'/districts')->assertOk()
            ->assertExactJson(['districts' => [['id' => District::query()->where('name', 'Chilonzor')->value('id'), 'name' => 'Chilonzor'], ['id' => District::query()->where('name', 'Yunusobod')->value('id'), 'name' => 'Yunusobod']]]);
        $this->getJson('/api/v1/ru/checkout/regions/'.$kazakhRegion->id.'/districts')->assertNotFound();
    }

    public function test_legacy_import_matches_regions_and_districts_by_name_across_sources(): void
    {
        $this->configureLegacyFixtures();
        foreach (['legacy_uz' => 7, 'legacy_kz' => 25] as $source => $namanganId) {
            $db = DB::connection($source);
            $db->statement('CREATE TABLE viloyat (id INTEGER PRIMARY KEY,country TEXT,name TEXT)');
            $db->statement('CREATE TABLE tuman (id INTEGER PRIMARY KEY,country TEXT,name TEXT,viloyat INTEGER)');
            $db->table('viloyat')->insert([['id' => $namanganId, 'country' => 'UZ', 'name' => 'Namangan viloyatii'], ['id' => 40, 'country' => 'UZ', 'name' => 'Абайская область (центр: Семей)']]);
            $db->table('tuman')->insert([['id' => 1, 'country' => 'UZ', 'name' => 'Chust', 'viloyat' => $namanganId], ['id' => 2, 'country' => 'UZ', 'name' => 'Семей', 'viloyat' => 40]]);
        }

        $first = app(LegacyGeographyImporter::class)->run();
        $repeated = app(LegacyGeographyImporter::class)->run();

        $this->assertSame([2, 2], [$first['regions'], $first['districts']]);
        $this->assertSame([0, 0], [$repeated['regions'], $repeated['districts']]);
        $this->assertDatabaseHas('regions', ['country' => 'UZ', 'name' => 'Namangan viloyati']);
        $this->assertDatabaseHas('regions', ['country' => 'KZ', 'name' => 'Абайская область (центр: Семей)']);
        $this->assertDatabaseHas('districts', ['country' => 'KZ', 'name' => 'Семей']);
        $this->assertDatabaseCount('regions', 2);
        $this->assertDatabaseCount('districts', 2);
    }
}
