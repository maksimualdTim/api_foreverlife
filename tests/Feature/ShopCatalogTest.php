<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Favorite;
use App\Models\Package;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductRegion;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class ShopCatalogTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('payment_settings')->where('id', 1)->update(['usd_uzs_rate' => '10000', 'usd_kzt_rate' => '500']);
    }

    private function product(ProductCategory $category, string $name, array $offers = ['uz' => ['price' => '10.00', 'pv' => 5, 'stock' => 3]]): Product
    {
        $product = Product::factory()->for($category, 'category')->create();
        $product->update(['translations' => collect($product->translations)->map(fn (array $translation, string $locale): array => [...$translation, 'name' => $name.' '.$locale])->all()]);
        foreach ($offers as $region => $offer) {
            ProductRegion::factory()->for($product)->create(['region' => $region, ...$offer]);
        }

        return $product;
    }

    public function test_catalog_shows_active_programs_and_categories_in_admin_order(): void
    {
        Package::query()->where('code', 'pro')->update(['is_active' => true, 'pv' => '250', 'activity_periods' => 8]);
        ProductCategory::factory()->create(['slug' => 'health', 'sort_order' => 1, 'translations' => ['ru' => ['name' => 'Здоровье'], 'uz' => ['name' => 'Salomatlik'], 'kk' => ['name' => 'Денсаулық']]]);
        ProductCategory::factory()->inactive()->create(['slug' => 'hidden']);

        $this->withHeader('X-Locale', 'uz')->getJson('/api/v1/catalog')->assertOk()
            ->assertHeader('Content-Language', 'uz')
            ->assertJsonCount(1, 'programs')
            ->assertJsonPath('programs.0.code', 'pro')
            ->assertJsonPath('programs.0.points', '250.00')
            ->assertJsonPath('programs.0.months', 8)
            ->assertJsonCount(3, 'categories')
            ->assertJsonPath('categories.0.slug', 'health')
            ->assertJsonPath('categories.0.name', 'Salomatlik')
            ->assertJsonPath('categories.1.slug', 'perfumery')
            ->assertJsonPath('categories.1.url', '/uz/catalog/perfumery')
            ->assertJsonPath('programs.0.url', '/uz/programs/pro')
            ->assertJsonMissingPath('seo');
    }

    public function test_category_pages_keep_old_urls_and_list_only_their_products_with_cursor_pages(): void
    {
        $perfumery = ProductCategory::query()->where('slug', 'perfumery')->sole();
        foreach (range(1, 14) as $number) {
            $this->product($perfumery, 'Aroma '.$number);
        }
        $this->product(ProductCategory::query()->where('slug', 'cosmetics')->sole(), 'Cream');

        $first = $this->getJson('/api/v1/catalog/products?category=perfumery')->assertOk();
        $first->assertOk()
            ->assertJsonPath('category.slug', 'perfumery')
            ->assertJsonPath('category.name', 'Парфюмерия')
            ->assertJsonCount(12, 'products.data')
            ->assertJsonPath('products.data.0.name', 'Aroma 1 ru')
            ->assertJsonPath('products.data.0.price', '100000.00')
            ->assertJsonPath('products.data.0.points', '5.00');
        $cursor = $first->json('products.next_cursor');
        $this->assertIsString($cursor);

        $this->getJson('/api/v1/catalog/products?category=perfumery&cursor='.urlencode($cursor))->assertOk()
            ->assertJsonCount(2, 'products.data')
            ->assertJsonPath('products.data.1.name', 'Aroma 14 ru')
            ->assertJsonPath('products.next_cursor', null);
        $this->getJson('/api/v1/catalog/products?category=cosmetics')->assertOk()
            ->assertJsonCount(1, 'products.data')
            ->assertJsonPath('products.data.0.name', 'Cream ru');
    }

    public function test_search_filters_by_the_localized_name_and_is_not_indexed(): void
    {
        $perfumery = ProductCategory::query()->where('slug', 'perfumery')->sole();
        $this->product($perfumery, 'Velvet');
        $this->product($perfumery, 'Noir');
        $this->product(ProductCategory::query()->where('slug', 'cosmetics')->sole(), 'Velvet cream');

        $this->getJson('/api/v1/catalog/products?category=perfumery&q=velv')->assertOk()
            ->assertJsonPath('query', 'velv')
            ->assertJsonCount(1, 'products.data')
            ->assertJsonPath('products.data.0.name', 'Velvet ru');
        $this->getJson('/api/v1/catalog/products?q=Velvet')->assertOk()
            ->assertJsonPath('category', null)
            ->assertJsonCount(2, 'products.data');
        $this->getJson('/api/v1/catalog/products?q='.str_repeat('a', 121))->assertUnprocessable()->assertJsonValidationErrors('q');
    }

    public function test_unknown_or_hidden_categories_are_missing(): void
    {
        ProductCategory::factory()->inactive()->create(['slug' => 'hidden']);

        $this->getJson('/api/v1/catalog/products?category=hidden')->assertNotFound();
        $this->getJson('/api/v1/catalog/products?category=unknown')->assertNotFound();
        $this->getJson('/api/v1/catalog/products?category=packages')->assertNotFound();
    }

    public function test_prices_and_points_follow_the_guest_region_header_and_the_partner_phone(): void
    {
        $product = $this->product(ProductCategory::query()->where('slug', 'cosmetics')->sole(), 'Serum', [
            'uz' => ['price' => '12.34', 'pv' => '7.25', 'stock' => 2], 'kk' => ['price' => '2.00', 'pv' => 3, 'stock' => 0]]);

        $this->getJson('/api/v1/catalog/products/'.$product->slug)->assertOk()
            ->assertJsonPath('product.price', '123400.00')
            ->assertJsonPath('product.points', '7.25')
            ->assertJsonPath('product.inStock', true)
            ->assertJsonPath('region.code', 'UZ');
        $this->withHeader('X-Region', 'KZ')->getJson('/api/v1/catalog/products/'.$product->slug)->assertOk()
            ->assertJsonPath('product.price', '1000.00')
            ->assertJsonPath('product.points', '3.00')
            ->assertJsonPath('product.inStock', false)
            ->assertJsonPath('region.currency', 'KZT');
        $partner = User::factory()->create(['phone' => '+7 701 234 56 78', 'market' => 'UZ']);
        $this->actingAs($partner)->withHeader('X-Region', 'UZ')->getJson('/api/v1/catalog/products/'.$product->slug)->assertOk()
            ->assertJsonPath('product.price', '1000.00')
            ->assertJsonPath('region.locked', true);
        DB::table('payment_settings')->where('id', 1)->update(['usd_kzt_rate' => '1000']);
        $this->withHeader('X-Region', 'KZ')->getJson('/api/v1/catalog/products/'.$product->slug)->assertOk()
            ->assertJsonPath('product.price', '2000.00');
    }

    public function test_product_page_keeps_every_detail_section_and_marks_the_notes_pyramid(): void
    {
        $product = $this->product(ProductCategory::query()->where('slug', 'perfumery')->sole(), 'Airia');
        $translations = $product->translations;
        $translations['ru']['product_type'] = 'Духи · 50 мл';
        $translations['ru']['details'] = [
            ['title' => 'Пирамида нот', 'content' => '<p>Верхние ноты: груша</p><p>Ноты сердца: жасмин</p><p>Базовые ноты: мускус</p>'],
            ['title' => 'Производитель', 'content' => '<p><strong>Seluz</strong></p>'],
        ];
        $product->update(['translations' => $translations]);
        $user = User::factory()->create();
        Favorite::factory()->create(['user_id' => $user->id, 'product_id' => $product->id]);

        $this->actingAs($user)->getJson('/api/v1/catalog/products/'.$product->slug)->assertOk()
            ->assertJsonPath('product.name', 'Airia ru')
            ->assertJsonPath('product.subtitle', 'Духи · 50 мл')
            ->assertJsonPath('product.favorited', true)
            ->assertJsonPath('product.category.slug', 'perfumery')
            ->assertJsonPath('product.sections.0.notes', true)
            ->assertJsonPath('product.sections.0.rows.1', ['label' => 'Ноты сердца', 'value' => 'жасмин'])
            ->assertJsonPath('product.sections.1.notes', false)
            ->assertJsonPath('product.sections.1.rows', null)
            ->assertJsonPath('product.sections.1.content', '<p><strong>Seluz</strong></p>')
            ->assertJsonPath('product.url', '/ru/products/'.$product->slug)
            ->assertJsonPath('product.category.url', '/ru/catalog/perfumery');
        $this->getJson('/api/v1/catalog/products/no-such-product')->assertNotFound();
    }
}
