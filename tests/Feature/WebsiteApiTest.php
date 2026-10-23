<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Package;
use Database\Seeders\ProductSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Catalogue data behind the public website pages (rendered by the Next.js frontend). */
final class WebsiteApiTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ProductSeeder::class);
    }

    public function test_home_products_keep_the_requested_order_with_regional_offers(): void
    {
        $this->withHeader('X-Locale', 'ru')
            ->getJson('/api/v1/website/products?'.http_build_query(['slugs' => ['airia', 'by-guli', 'forever-life-essence', 'forever-life-sunset', 'does-not-exist']]))
            ->assertOk()
            ->assertJsonCount(4, 'data')
            ->assertJsonPath('data.0.slug', 'airia')
            ->assertJsonPath('data.0.url', '/ru/products/airia')
            ->assertJsonStructure(['data' => [['slug', 'name', 'subtitle', 'category', 'image', 'offers' => ['UZ' => ['price', 'pv', 'stock']]]]])
            ->assertJsonPath('data.3.slug', 'forever-life-sunset');
    }

    public function test_product_images_are_absolute_urls_of_files_served_by_the_api(): void
    {
        $image = $this->getJson('/api/v1/website/products?'.http_build_query(['slugs' => ['forever-life-silk-face']]))
            ->assertOk()
            ->json('data.0.image');

        $this->assertSame('http://localhost/website/media/c041d5497aa5fc7c.webp', $image['src']);
        $this->assertSame('http://localhost/website/media/a150417fc6904f76.webp 400w, http://localhost/website/media/c041d5497aa5fc7c.webp 800w', $image['srcset']);
        $this->assertFileExists(public_path('website/media/c041d5497aa5fc7c.webp'));
    }

    public function test_uploaded_images_are_served_without_the_storage_symlink(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('products/photo.png', 'image-bytes');

        $this->get('/storage/products/photo.png')->assertOk();
        $this->get('/storage/products/missing.png')->assertNotFound();
    }

    public function test_product_cards_require_slugs(): void
    {
        $this->getJson('/api/v1/website/products')->assertUnprocessable()->assertJsonValidationErrors('slugs');
    }

    public function test_business_programs_list_active_pro_and_elite(): void
    {
        Package::factory()->create(['slug' => 'elite-program', 'name' => 'Elite', 'program' => 'C', 'pv' => '500', 'activity_periods' => 15, 'prices' => ['UZ' => '900.00', 'KZ' => '950.00']]);
        Package::factory()->create(['slug' => 'pro-program', 'name' => 'Pro', 'program' => 'B', 'pv' => '250', 'activity_periods' => 8, 'prices' => ['UZ' => '500.00', 'KZ' => '600.00']]);
        Package::factory()->create(['slug' => 'retired-program', 'program' => 'B', 'is_active' => false]);
        Package::query()->whereIn('code', ['pro', 'elite'])->update(['is_active' => false]);

        $this->getJson('/api/v1/website/programs')->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.code', 'pro')
            ->assertJsonPath('data.0.pv', '250.00')
            ->assertJsonPath('data.0.periods', 8)
            ->assertJsonPath('data.0.prices.UZ', '500.00')
            ->assertJsonPath('data.0.prices.KZ', '600.00')
            ->assertJsonPath('data.1.code', 'elite')
            ->assertJsonPath('data.1.pv', '500.00');
    }

    public function test_business_programs_are_empty_when_none_are_active(): void
    {
        Package::query()->update(['is_active' => false]);

        $this->getJson('/api/v1/website/programs')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_sitemap_data_lists_every_catalogue_product(): void
    {
        $response = $this->getJson('/api/v1/website/sitemap')->assertOk();

        $this->assertCount(21, $response->json('products'));
        $this->assertContains('airia', $response->json('products'));
    }

    public function test_laravel_serves_no_public_pages_or_legacy_redirects(): void
    {
        foreach (['/ru', '/ru/about', '/sitemap.xml', '/catalog', '/?p=390', '/wp-content/uploads/unknown.pdf'] as $path) {
            $this->get($path)->assertNotFound();
        }
    }
}
