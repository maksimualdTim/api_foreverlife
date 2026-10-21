<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\CartItem;
use App\Models\Package;
use App\Models\PackageVariant;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\CommerceFixtures;
use Tests\Support\InteractsWithApi;
use Tests\TestCase;

final class ShopProgramTest extends TestCase
{
    use CommerceFixtures;
    use InteractsWithApi;
    use LazilyRefreshDatabase;

    private function program(string $code, array $attributes = []): Package
    {
        $package = Package::query()->where('code', $code)->sole();
        $package->update(['is_active' => true, 'prices' => ['UZ' => '100.00', 'KZ' => '120.00'], ...$attributes]);

        return $package;
    }

    public function test_migration_marks_the_b_program_as_pro_and_creates_an_inactive_elite_program(): void
    {
        $migration = require database_path('migrations/2026_10_16_202341_add_code_to_packages_table.php');
        $migration->down();
        DB::table('packages')->delete();
        $pro = Package::factory()->create(['slug' => 'b-program', 'program' => 'B']);

        $migration->up();

        $this->assertSame('pro', $pro->fresh()->code);
        $elite = Package::query()->where('code', 'elite')->sole();
        $this->assertSame('C', $elite->program);
        $this->assertFalse($elite->is_active);
        $this->assertSame('500.00', $elite->pv);
        $this->assertSame(15, $elite->activity_periods);
        $this->assertSame(['KZ' => '0.00', 'UZ' => '0.00'], $elite->prices);
        $this->assertDatabaseCount('packages', 2);
    }

    public function test_admin_lists_only_pro_and_elite_and_cannot_create_programs(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $legacy = Package::factory()->create(['name' => 'Legacy package']);

        $this->actingAs($admin)->getJson('/api/v1/admin/packages')->assertOk()
            ->assertJsonCount(2, 'packages')
            ->assertJsonPath('packages.0.code', 'pro')
            ->assertJsonPath('packages.1.code', 'elite');
        $this->getJson('/api/v1/admin/packages/create')->assertNotFound();
        $this->postJson('/api/v1/admin/packages', ['name' => 'New'])->assertMethodNotAllowed();
        $this->deleteJson('/api/v1/admin/packages/'.$legacy->id)->assertMethodNotAllowed();
        $this->getJson('/api/v1/admin/packages/'.$legacy->id)->assertNotFound();
        $this->assertDatabaseCount('packages', 3);
    }

    public function test_admin_edits_a_program_without_changing_its_program_letter(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $product = $this->product();
        $elite = Package::query()->where('code', 'elite')->sole();
        $data = ['slug' => 'elite', 'name' => 'ELITE', 'description' => 'Program', 'program' => 'B', 'prices' => ['UZ' => '400.00', 'KZ' => '420.00'], 'pv' => '500', 'activity_periods' => 15, 'is_active' => true,
            'variants' => [['name' => 'Care', 'is_active' => true, 'products' => [['product_id' => $product->id, 'quantity' => 2]]]]];

        $this->actingAs($admin)->putJson('/api/v1/admin/packages/'.$elite->id, $data)->assertOk()->assertJsonPath('package.id', $elite->id)
            ->assertJsonPath('package.variants.0.name', 'Care');

        $elite->refresh();
        $this->assertSame('C', $elite->program);
        $this->assertTrue($elite->is_active);
        $this->assertSame(['KZ' => '420.00', 'UZ' => '400.00'], $elite->prices);
        $this->assertSame('Care', $elite->variants()->sole()->name);
    }

    public function test_program_page_lists_active_variants_with_points_and_months(): void
    {
        $pro = $this->program('pro', ['pv' => '250', 'activity_periods' => 8]);
        $first = PackageVariant::factory()->for($pro)->create(['name' => 'Perfume set']);
        PackageVariant::factory()->for($pro)->create(['name' => 'Hidden set', 'is_active' => false]);
        $second = PackageVariant::factory()->for($pro)->create(['name' => 'Care set']);

        $this->getJson('/api/v1/catalog/programs/pro')->assertOk()
            ->assertJsonPath('program.code', 'pro')
            ->assertJsonPath('program.points', '250.00')
            ->assertJsonPath('program.months', 8)
            ->assertJsonCount(2, 'variants')
            ->assertJsonPath('variants.0.id', $first->id)
            ->assertJsonPath('variants.1.name', 'Care set')
            ->assertJsonPath('variants.1.url', '/ru/programs/pro/'.$second->id)
            ->assertJsonPath('program.url', '/ru/programs/pro');
    }

    public function test_inactive_programs_and_foreign_or_inactive_variants_are_not_found(): void
    {
        $pro = $this->program('pro');
        $hidden = PackageVariant::factory()->for($pro)->create(['is_active' => false]);
        $elite = Package::query()->where('code', 'elite')->sole();
        $eliteVariant = PackageVariant::factory()->for($elite)->create();

        $this->getJson('/api/v1/catalog/programs/elite')->assertNotFound();
        $this->getJson('/api/v1/catalog/programs/elite/variants/'.$eliteVariant->id)->assertNotFound();
        $this->getJson('/api/v1/catalog/programs/pro/variants/'.$hidden->id)->assertNotFound();
        $this->getJson('/api/v1/catalog/programs/pro/variants/'.$eliteVariant->id)->assertNotFound();
        $this->getJson('/api/v1/catalog/programs/basic')->assertNotFound();
    }

    public function test_variant_page_shows_fixed_contents_and_the_cost_in_the_visitor_currency(): void
    {
        DB::table('payment_settings')->where('id', 1)->update(['usd_uzs_rate' => '10000', 'usd_kzt_rate' => '500']);
        $elite = $this->program('elite', ['pv' => '500', 'activity_periods' => 15]);
        $variant = PackageVariant::factory()->for($elite)->create(['name' => 'Face care']);
        $serum = $this->product(stock: 5);
        $variant->products()->attach($serum, ['quantity' => 2]);

        $this->getJson('/api/v1/catalog/programs/elite/variants/'.$variant->id)->assertOk()
            ->assertJsonPath('variant.name', 'Face care')
            ->assertJsonPath('program.points', '500.00')
            ->assertJsonPath('program.months', 15)
            ->assertJsonPath('variant.contents.0.name', $serum->translations['ru']['name'])
            ->assertJsonPath('variant.contents.0.quantity', 2)
            ->assertJsonPath('variant.price', '1000000.00')
            ->assertJsonPath('variant.available', true);
        $this->withHeader('X-Region', 'KZ')->getJson('/api/v1/catalog/programs/elite/variants/'.$variant->id)->assertOk()
            ->assertJsonPath('variant.price', '60000.00')
            ->assertJsonPath('variant.available', false);
    }

    public function test_paying_for_a_variant_adds_it_to_the_cart_and_opens_checkout(): void
    {
        $user = User::factory()->create();
        $pro = $this->program('pro');
        $variant = PackageVariant::factory()->for($pro)->create();
        $variant->products()->attach($this->product(), ['quantity' => 1]);

        $this->actingAs($user)->postJson('/api/v1/ru/cart', ['type' => 'package_purchase', 'package_variant_id' => $variant->id])
            ->assertOk()->assertJsonPath('status', 'added')->assertJsonPath('cartCount', 1);
        $this->getJson('/api/v1/ru/checkout')->assertOk()->assertJsonPath('quote.lines.0.type', 'package_purchase');

        $this->assertSame(1, CartItem::query()->where('user_id', $user->id)->where('package_variant_id', $variant->id)->sole()->quantity);
    }

    public function test_guest_payment_goes_through_the_shopping_intent_to_login(): void
    {
        $pro = $this->program('pro');
        $variant = PackageVariant::factory()->for($pro)->create();

        $this->api('POST', '/ru/shopping/intent', ['action' => 'cart', 'type' => 'package_purchase', 'package_variant_id' => $variant->id])
            ->assertOk()->assertJsonPath('status', 'remembered');

        $this->assertSame('package_purchase', $this->flowState('shopping.intent.type'));
        $this->assertSame('ru', $this->flowState('shopping.intent.locale'));
    }

    public function test_legacy_package_lookup_names_the_program_and_its_active_sets(): void
    {
        $pro = $this->program('pro');
        $variant = PackageVariant::factory()->for($pro)->create();
        PackageVariant::factory()->for($pro)->create(['is_active' => false]);
        $legacy = Package::factory()->create();

        $this->getJson('/api/v1/catalog/packages/'.$pro->slug)->assertOk()
            ->assertExactJson(['code' => 'pro', 'variants' => [$variant->id]]);
        $this->getJson('/api/v1/catalog/packages/'.$legacy->slug)->assertNotFound();
    }
}
