<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class ProductCategoryTest extends TestCase
{
    use LazilyRefreshDatabase;

    /** @return array<string, mixed> */
    private function payload(array $overrides = []): array
    {
        return [
            'slug' => 'face-care',
            'translations' => [
                'ru' => ['name' => 'Уход за лицом'],
                'uz' => ['name' => 'Yuz parvarishi'],
                'kk' => ['name' => 'Бет күтімі'],
            ],
            'sort_order' => 3,
            'is_active' => true,
            ...$overrides,
        ];
    }

    public function test_migration_creates_existing_categories_with_their_translated_names(): void
    {
        $perfumery = ProductCategory::query()->where('slug', 'perfumery')->sole();
        $cosmetics = ProductCategory::query()->where('slug', 'cosmetics')->sole();

        $this->assertEquals(['ru' => ['name' => 'Парфюмерия'], 'uz' => ['name' => 'Parfyumeriya'], 'kk' => ['name' => 'Парфюмерия']], $perfumery->translations);
        $this->assertSame('Shaxsiy parvarish', $cosmetics->translations['uz']['name']);
        $this->assertTrue($perfumery->is_active);
        $this->assertLessThan($cosmetics->sort_order, $perfumery->sort_order);
    }

    public function test_migration_moves_products_from_category_keys_to_category_rows(): void
    {
        $migration = require database_path('migrations/2026_10_16_202340_create_product_categories_table.php');
        $migration->down();
        $this->assertTrue(DB::getSchemaBuilder()->hasColumn('products', 'category_key'));
        $productId = DB::table('products')->insertGetId(['slug' => 'aroma', 'category_key' => 'perfumery', 'sku' => '', 'translations' => '{}', 'gallery' => '[]', 'created_at' => now(), 'updated_at' => now()]);

        $migration->up();

        $this->assertFalse(DB::getSchemaBuilder()->hasColumn('products', 'category_key'));
        $this->assertSame(ProductCategory::query()->where('slug', 'perfumery')->value('id'), DB::table('products')->where('id', $productId)->value('category_id'));
    }

    public function test_admin_creates_updates_and_lists_categories_with_an_image(): void
    {
        Storage::fake('public');
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->postJson('/api/v1/admin/categories', [...$this->payload(), 'image' => UploadedFile::fake()->image('face.jpg', 800, 600)])
            ->assertCreated()->assertJsonPath('category.slug', 'face-care');

        $category = ProductCategory::query()->where('slug', 'face-care')->sole();
        $this->assertSame('Бет күтімі', $category->translations['kk']['name']);
        Storage::disk('public')->assertExists($category->image_path);

        $this->putJson('/api/v1/admin/categories/'.$category->id, $this->payload(['slug' => 'face', 'is_active' => false, 'remove_image' => true]))->assertSuccessful();

        $category->refresh();
        $this->assertSame('face', $category->slug);
        $this->assertFalse($category->is_active);
        $this->assertNull($category->image_path);
        $this->getJson('/api/v1/admin/categories')->assertOk()
            ->assertJsonCount(3, 'categories')
            ->assertJsonPath('categories.0.slug', 'face')
            ->assertJsonPath('categories.0.products_count', 0);
        $this->getJson('/api/v1/admin/categories/'.$category->id)->assertOk()
            ->assertJsonPath('category.translations.uz.name', 'Yuz parvarishi');
    }

    public function test_category_validation_requires_every_language_and_a_unique_safe_slug(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->postJson('/api/v1/admin/categories', $this->payload(['slug' => 'perfumery', 'translations' => ['ru' => ['name' => 'Только русский']]]))
            ->assertJsonValidationErrors(['slug', 'translations.uz.name', 'translations.kk.name']);
        $this->postJson('/api/v1/admin/categories', $this->payload(['slug' => '../face']))->assertJsonValidationErrors('slug');

        $this->assertDatabaseCount('product_categories', 2);
    }

    public function test_category_with_products_cannot_be_deleted_but_an_empty_one_can(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $used = ProductCategory::factory()->create();
        Product::factory()->for($used, 'category')->create();
        $empty = ProductCategory::factory()->create();

        $this->actingAs($admin)->deleteJson('/api/v1/admin/categories/'.$used->id)->assertJsonValidationErrors('category');
        $this->deleteJson('/api/v1/admin/categories/'.$empty->id)->assertNoContent();

        $this->assertModelExists($used);
        $this->assertModelMissing($empty);
    }

    public function test_only_admins_manage_categories(): void
    {
        $category = ProductCategory::factory()->create();

        $this->getJson('/api/v1/admin/categories')->assertUnauthorized();
        $this->actingAs(User::factory()->create(['role' => 'manager']))->getJson('/api/v1/admin/categories')->assertForbidden();
        $this->deleteJson('/api/v1/admin/categories/'.$category->id)->assertForbidden();
        $this->assertModelExists($category);
    }

    public function test_product_form_offers_categories_and_saves_the_selected_one_with_its_names(): void
    {
        Storage::fake('public');
        $admin = User::factory()->create(['role' => 'admin']);
        $category = ProductCategory::factory()->create(['translations' => ['ru' => ['name' => 'Здоровье'], 'uz' => ['name' => 'Salomatlik'], 'kk' => ['name' => 'Денсаулық']]]);
        $product = Product::factory()->create();

        $this->actingAs($admin)->getJson('/api/v1/admin/products/'.$product->id)->assertOk()
            ->assertJsonPath('product.category_id', $product->category_id);
        $this->getJson('/api/v1/admin/categories')->assertOk()->assertJsonCount(3, 'categories')
            ->assertJsonStructure(['categories' => [['id', 'name', 'is_active']]]);
        $data = [...$product->only(['slug', 'sku', 'translations']), 'category_id' => $category->id, 'gallery' => array_column($product->gallery, 'src'),
            'regions' => ['uz' => ['price' => '1', 'pv' => 1, 'stock' => 1], 'kk' => ['price' => '1', 'pv' => 1, 'stock' => 1]]];
        $this->putJson('/api/v1/admin/products/'.$product->id, $data)->assertSuccessful();

        $product->refresh();
        $this->assertSame($category->id, $product->category_id);
        $this->assertSame('Денсаулық', $product->translations['kk']['category']);
        $this->assertSame($category->slug, $product->category_key);
        $this->putJson('/api/v1/admin/products/'.$product->id, [...$data, 'category_id' => 999999])->assertJsonValidationErrors('category_id');
    }
}
