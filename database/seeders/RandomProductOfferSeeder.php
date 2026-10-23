<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Product;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Random prices (conventional units), PV and stock for every product in both
 * regions, for testing the storefront. About one offer in ten is out of stock.
 * Run: php artisan db:seed --class=RandomProductOfferSeeder
 */
class RandomProductOfferSeeder extends Seeder
{
    private const REGIONS = ['uz', 'kk'];

    public function run(): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('RandomProductOfferSeeder may not run in production.');
        }

        DB::transaction(function (): void {
            DB::select("SELECT pg_advisory_xact_lock(hashtextextended('commerce-catalog', 0))");
            foreach (Product::query()->orderBy('id')->get() as $product) {
                foreach (self::REGIONS as $region) {
                    $product->regions()->updateOrCreate(['region' => $region], [
                        'price' => number_format(fake()->randomFloat(2, 5, 150), 2, '.', ''),
                        'pv' => fake()->numberBetween(1, 60),
                        'stock' => fake()->boolean(90) ? fake()->numberBetween(1, 500) : 0,
                    ]);
                }
            }
        });
    }
}
