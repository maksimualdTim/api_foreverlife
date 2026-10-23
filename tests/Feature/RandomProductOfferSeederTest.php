<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Product;
use App\Models\ProductRegion;
use Database\Seeders\RandomProductOfferSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use RuntimeException;
use Tests\TestCase;

final class RandomProductOfferSeederTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_every_product_gets_random_offers_in_both_regions(): void
    {
        $priced = Product::factory()->has(ProductRegion::factory()->state(['region' => 'uz', 'price' => '0.00', 'pv' => 0, 'stock' => 0]), 'regions')->create();
        $unpriced = Product::factory()->create();

        $this->seed(RandomProductOfferSeeder::class);

        foreach ([$priced, $unpriced] as $product) {
            $offers = $product->regions()->get()->keyBy('region');
            $this->assertEqualsCanonicalizing(['uz', 'kk'], $offers->keys()->all());
            foreach ($offers as $offer) {
                $this->assertGreaterThanOrEqual(5, (float) $offer->price);
                $this->assertLessThanOrEqual(150, (float) $offer->price);
                $this->assertGreaterThanOrEqual(1, $offer->pv);
                $this->assertLessThanOrEqual(500, $offer->stock);
            }
        }
        $this->assertSame(1, $priced->regions()->where('region', 'uz')->count());
    }

    public function test_it_refuses_to_run_in_production(): void
    {
        $this->app['env'] = 'production';

        $this->expectException(RuntimeException::class);
        (new RandomProductOfferSeeder)->run();
    }
}
