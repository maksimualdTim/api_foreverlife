<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductRegion;
use App\Models\User;
use Database\Seeders\ProductSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class ProductTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_admin_can_view_the_product_list_create_form_and_edit_form(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $product = Product::factory()->has(ProductRegion::factory()->state(['region' => 'uz']), 'regions')->create();

        $this->actingAs($admin)->getJson('/api/v1/admin/products')
            ->assertOk()
            ->assertJsonCount(1, 'products.data')
            ->assertJsonPath('products.data.0.id', $product->id);
        $this->getJson('/api/v1/admin/products/'.$product->id)
            ->assertOk()
            ->assertJsonPath('product.slug', $product->slug)
            ->assertJsonPath('product.regions.uz', ['price' => '120000.00', 'pv' => '10.00', 'stock' => 5]);
    }

    public static function adminEndpoints(): array
    {
        return [
            ['GET', '/api/v1/admin/products'],
            ['POST', '/api/v1/admin/products'],
            ['GET', '/api/v1/admin/products/1'],
            ['PUT', '/api/v1/admin/products/1'],
            ['DELETE', '/api/v1/admin/products/1'],
        ];
    }

    #[DataProvider('adminEndpoints')]
    public function test_guests_are_rejected_for_all_product_endpoints(string $method, string $url): void
    {
        $this->json($method, $url)->assertUnauthorized();
    }

    public static function nonAdminRoles(): array
    {
        return [['partner'], ['manager'], ['accountant'], ['storekeeper']];
    }

    #[DataProvider('nonAdminRoles')]
    public function test_non_admin_roles_cannot_read_or_modify_products(string $role): void
    {
        $user = User::factory()->create(['role' => $role]);
        $product = Product::factory()->create();

        $this->actingAs($user)->getJson('/api/v1/admin/products')->assertForbidden();
        $this->postJson('/api/v1/admin/products', [])->assertForbidden();
        $this->getJson('/api/v1/admin/products/'.$product->id)->assertForbidden();
        $this->putJson('/api/v1/admin/products/'.$product->id, [])->assertForbidden();
        $this->deleteJson('/api/v1/admin/products/'.$product->id)->assertForbidden();

        $this->assertModelExists($product);
        $this->assertDatabaseCount('products', 1);
    }

    public function test_admin_creates_translations_gallery_and_both_regional_offers(): void
    {
        Storage::fake('public');
        $admin = User::factory()->create(['role' => 'admin']);
        $data = $this->payload();
        $data['ignored'] = 'must not persist';
        unset($data['gallery']);

        $response = $this->actingAs($admin)->postJson('/api/v1/admin/products', $data);

        $product = Product::query()->sole();
        $response->assertCreated()->assertJsonPath('product.id', $product->id)->assertJsonMissingPath('product.ignored');
        $this->assertSame('silk-face', $product->slug);
        foreach (['ru', 'kk', 'uz'] as $locale) {
            $this->assertSame('Product '.$locale, $product->translations[$locale]['name']);
            $this->assertSame('<p><strong>Care</strong></p>', $product->translations[$locale]['short_description']);
        }
        $this->assertDatabaseHas('product_regions', ['product_id' => $product->id, 'region' => 'uz', 'price' => '120000.50', 'pv' => '12.75', 'stock' => 0]);
        $this->assertDatabaseHas('product_regions', ['product_id' => $product->id, 'region' => 'kk', 'price' => '5000.25', 'pv' => 9, 'stock' => 7]);
        Storage::disk('public')->assertExists($product->gallery[0]['path']);
    }

    public function test_update_reorders_retained_images_replaces_uploads_and_saves_zero_values(): void
    {
        Storage::fake('public');
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->postJson('/api/v1/admin/products', $this->payload())->assertSuccessful();
        $product = Product::query()->sole();
        $oldPath = $product->gallery[0]['path'];
        $data = $this->payload();
        $data['regions']['kk'] = ['price' => '0', 'pv' => 0, 'stock' => 0];
        $data['translations']['uz']['name'] = 'Updated';
        $data['_method'] = 'put';

        $this->postJson('/api/v1/admin/products/'.$product->id, $data)->assertSuccessful();

        $product->refresh();
        $this->assertSame('Updated', $product->translations['uz']['name']);
        $this->assertSame(2, $product->regions()->count());
        Storage::disk('public')->assertMissing($oldPath);
        Storage::disk('public')->assertExists($product->gallery[0]['path']);
        $this->assertDatabaseHas('product_regions', ['product_id' => $product->id, 'region' => 'kk', 'price' => '0.00', 'pv' => 0, 'stock' => 0]);

        $gallery = config('website.products.forever-life-silk-face.images');
        $product->update(['gallery' => [$gallery[0], $gallery[1]]]);
        $data['gallery'] = [$gallery[1]['src'], $gallery[0]['src']];
        $data['images'] = [];
        $this->putJson('/api/v1/admin/products/'.$product->id, $data)->assertSuccessful();
        $this->assertSame([$gallery[1]['src'], $gallery[0]['src']], array_column($product->fresh()->gallery, 'src'));
    }

    public function test_delete_removes_the_product_regional_offers_uploaded_images_and_public_url(): void
    {
        Storage::fake('public');
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->postJson('/api/v1/admin/products', $this->payload());
        $product = Product::query()->sole();
        $path = $product->gallery[0]['path'];

        $this->deleteJson('/api/v1/admin/products/'.$product->id)->assertNoContent();

        $this->assertModelMissing($product);
        $this->assertDatabaseCount('product_regions', 0);
        Storage::disk('public')->assertMissing($path);
        $this->getJson('/api/v1/catalog/products/silk-face')->assertNotFound();
        $this->getJson('/api/v1/website/products?'.http_build_query(['slugs' => ['silk-face']]))->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/website/sitemap')->assertOk()->assertJsonMissing(['silk-face']);
    }

    public function test_creation_requires_all_languages_both_regions_and_a_gallery(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->postJson('/api/v1/admin/products', [])->assertJsonValidationErrors([
            'slug', 'category_id', 'translations.ru', 'translations.kk', 'translations.uz', 'regions.kk', 'regions.uz', 'gallery',
        ]);

        $this->assertDatabaseCount('products', 0);
        $this->assertDatabaseCount('product_regions', 0);
    }

    public static function invalidValues(): array
    {
        return [
            'negative price' => ['regions.uz.price', '-0.01'],
            'too precise price' => ['regions.kk.price', '1.234'],
            'oversized price' => ['regions.uz.price', '1000000000000'],
            'negative pv' => ['regions.kk.pv', -1],
            'too precise pv' => ['regions.uz.pv', '1.234'],
            'oversized pv' => ['regions.uz.pv', '1000000000000'],
            'negative stock' => ['regions.uz.stock', -1],
            'fractional stock' => ['regions.kk.stock', '0.5'],
            'oversized stock' => ['regions.uz.stock', '2147483648'],
            'missing translation' => ['translations.kk.name', ''],
            'non-numeric category' => ['category_id', 'cosmetics'],
            'missing type' => ['translations.ru.product_type', ''],
            'missing description' => ['translations.kk.short_description', ''],
            'missing details' => ['translations.uz.details', []],
            'associative details' => ['translations.uz.details', ['wrong' => ['title' => 'Title', 'content' => '<p>Content</p>']]],
            'empty rich description' => ['translations.kk.short_description', '<p><br></p>'],
            'empty rich details' => ['translations.uz.details.0.content', '<p>&nbsp;</p>'],
            'active content only' => ['translations.ru.short_description', '<script>alert(1)</script>'],
            'invalid category' => ['category_id', 999999],
            'invalid slug' => ['slug', '../invalid'],
            'foreign image path' => ['gallery.0', '/storage/private.jpg'],
            'unexpected region' => ['regions.ru', ['price' => 0, 'pv' => 0, 'stock' => 0]],
        ];
    }

    #[DataProvider('invalidValues')]
    public function test_invalid_product_input_is_rejected_without_persisting_changes(string $field, mixed $value): void
    {
        Storage::fake('public');
        $admin = User::factory()->create(['role' => 'admin']);
        $data = $this->payload();
        data_set($data, $field, $value);

        $this->actingAs($admin)->postJson('/api/v1/admin/products', $data)
            ->assertJsonValidationErrors($field === 'regions.ru' ? 'regions' : $field);

        $this->assertDatabaseCount('products', 0);
        Storage::disk('public')->assertDirectoryEmpty('products');
    }

    public function test_duplicate_slugs_and_unsafe_or_oversized_images_are_rejected(): void
    {
        Storage::fake('public');
        $admin = User::factory()->create(['role' => 'admin']);
        Product::factory()->create(['slug' => 'silk-face']);
        $data = $this->payload();
        $data['images'] = [UploadedFile::fake()->create('script.svg', 20, 'image/svg+xml'), UploadedFile::fake()->image('large.jpg')->size(5121)];

        $this->actingAs($admin)->postJson('/api/v1/admin/products', $data)->assertJsonValidationErrors(['slug', 'images.0', 'images.1']);

        $this->assertDatabaseCount('products', 1);
        Storage::disk('public')->assertDirectoryEmpty('products');
    }

    public function test_rich_text_keeps_formatting_and_safe_links_while_removing_active_content(): void
    {
        Storage::fake('public');
        $admin = User::factory()->create(['role' => 'admin']);
        $data = $this->payload();
        $data['translations']['ru']['name'] = '<script>unsafeName()</script>';
        $data['translations']['ru']['short_description'] = '<p onclick="unsafe()"><strong>Care</strong><script>unsafe()</script><img src=x onerror=unsafe()></p>';
        $data['translations']['ru']['details'][0]['content'] = '<ul><li>Safe</li></ul><a href="javascript:unsafe()">Unsafe link</a><a href="https://example.com/certificate.pdf" onclick="unsafe()">Certificate</a><svg><script>unsafe()</script></svg><iframe srcdoc="unsafe()"></iframe>';

        $this->actingAs($admin)->postJson('/api/v1/admin/products', $data)->assertSuccessful();

        $product = Product::query()->sole();
        $this->assertSame('<p><strong>Care</strong></p>', $product->translations['ru']['short_description']);
        $response = $this->getJson('/api/v1/catalog/products/silk-face');
        $response->assertOk()
            ->assertJsonPath('product.name', '<script>unsafeName()</script>')
            ->assertJsonPath('product.description', '<p><strong>Care</strong></p>');
        $details = $response->json('product.sections.0.content');
        $this->assertStringContainsString('<ul><li>Safe</li></ul>', $details);
        $this->assertStringContainsString('href="https://example.com/certificate.pdf"', $details);
        foreach (['onclick=', 'javascript:', '<iframe', 'onerror=', '<svg><script>'] as $unsafe) {
            $this->assertStringNotContainsString($unsafe, $details);
        }
        $this->assertStringNotContainsString('<script>', $details);
    }

    public function test_public_pages_use_saved_translations_and_both_regions_with_uzbekistan_as_default(): void
    {
        Storage::fake('public');
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->postJson('/api/v1/admin/products', $this->payload())->assertSuccessful();

        $this->withHeader('X-Locale', 'kk')->getJson('/api/v1/catalog/products/silk-face')->assertOk()
            ->assertJsonPath('product.name', 'Product kk')
            ->assertJsonPath('region.code', 'UZ')
            ->assertJsonPath('product.price', '1452006050.00')
            ->assertJsonPath('product.points', '12.75')
            ->assertJsonPath('product.inStock', false);
        $this->withHeader('X-Locale', 'uz')->getJson('/api/v1/catalog/products?category=cosmetics')->assertOk()
            ->assertJsonPath('products.data.0.name', 'Product uz')
            ->assertJsonPath('products.data.0.price', '1452006050.00');
        $this->withHeader('X-Locale', 'ru')->getJson('/api/v1/catalog/products?category=cosmetics&q=Product')->assertOk()
            ->assertJsonPath('products.data.0.name', 'Product ru');
        auth()->forgetGuards();
        $this->withHeaders(['X-Locale' => 'kk', 'X-Region' => 'KZ'])->getJson('/api/v1/catalog/products/silk-face')->assertOk()
            ->assertJsonPath('product.price', '2450122.50')
            ->assertJsonPath('product.points', '9.00')
            ->assertJsonPath('product.inStock', true);
    }

    public function test_product_edits_change_the_public_etag_price_and_stock_badge(): void
    {
        $product = Product::factory()->has(ProductRegion::factory()->state(['stock' => 0]), 'regions')->create();
        $initial = $this->getJson('/api/v1/catalog/products/'.$product->slug)->assertOk()
            ->assertJsonPath('product.inStock', false);
        $product->regions()->where('region', 'uz')->update(['price' => '99000.00', 'pv' => 25, 'stock' => 2]);

        $updated = $this->withHeaders(['If-None-Match' => (string) $initial->headers->get('ETag')])->getJson('/api/v1/catalog/products/'.$product->slug);

        $updated->assertOk()
            ->assertJsonPath('product.price', '1197900000.00')
            ->assertJsonPath('product.points', '25.00')
            ->assertJsonPath('product.inStock', true);
    }

    public function test_catalog_import_preserves_existing_details_and_does_not_overwrite_admin_changes(): void
    {
        $this->seed(ProductSeeder::class);
        $product = Product::query()->where('slug', 'forever-life-silk-face')->firstOrFail();
        $product->regions()->where('region', 'uz')->update(['price' => '123.45', 'stock' => 3]);
        $count = Product::query()->count();

        $this->seed(ProductSeeder::class);

        $this->assertDatabaseCount('products', $count);
        $this->assertDatabaseHas('product_regions', ['product_id' => $product->id, 'region' => 'uz', 'price' => '123.45', 'stock' => 3]);
        $page = json_encode($this->getJson('/api/v1/catalog/products/forever-life-silk-face')->json('product'), JSON_UNESCAPED_UNICODE);
        foreach (['Sodium Lauroyl Sarcosinate', 'Состав (на русском)', '100 мл'] as $text) {
            $this->assertStringContainsString($text, $page);
        }
    }

    /** @return array<string, mixed> */
    private function payload(): array
    {
        $translations = [];
        foreach (['ru', 'kk', 'uz'] as $locale) {
            $translations[$locale] = [
                'name' => 'Product '.$locale,
                'category' => 'Care '.$locale,
                'product_type' => 'Foam, 100 ml '.$locale,
                'short_description' => '<p><strong>Care</strong></p>',
                'details' => [['title' => 'Details '.$locale, 'content' => '<p>Ingredients '.$locale.'</p>']],
            ];
        }

        return [
            'slug' => 'silk-face',
            'category_id' => ProductCategory::query()->where('slug', 'cosmetics')->value('id'),
            'sku' => 'SKU-1',
            'translations' => $translations,
            'regions' => ['uz' => ['price' => '120000.50', 'pv' => '12.75', 'stock' => 0], 'kk' => ['price' => '5000.25', 'pv' => 9, 'stock' => 7]],
            'gallery' => [],
            'images' => [UploadedFile::fake()->image('product.jpg', 640, 800)],
        ];
    }
}
