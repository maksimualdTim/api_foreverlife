<?php

namespace Database\Factories;

use App\Models\Product;
use App\Models\ProductRegion;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ProductRegion> */
class ProductRegionFactory extends Factory
{
    public function definition(): array
    {
        return [
            'product_id' => Product::factory(),
            'region' => 'uz',
            'price' => '120000.00',
            'pv' => 10,
            'stock' => 5,
        ];
    }
}
