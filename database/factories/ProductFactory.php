<?php

namespace Database\Factories;

use App\Models\Product;
use App\Models\ProductCategory;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Product> */
class ProductFactory extends Factory
{
    public function definition(): array
    {
        $translations = [];
        foreach (['ru', 'kk', 'uz'] as $locale) {
            $translations[$locale] = [
                'name' => fake()->words(3, true),
                'category' => trans('website.types.cosmetics', [], $locale),
                'product_type' => '100 ml',
                'short_description' => '<p>'.fake()->sentence().'</p>',
                'details' => [['title' => 'Details', 'content' => '<p>'.fake()->paragraph().'</p>']],
            ];
        }

        return [
            'slug' => fake()->unique()->slug(),
            'category_id' => fn (): int => ProductCategory::query()->firstOrCreate(['slug' => 'cosmetics'], ProductCategory::factory()->raw(['slug' => 'cosmetics']))->id,
            'sku' => '',
            'translations' => $translations,
            'gallery' => [config('website.products.forever-life-silk-face.images.0')],
        ];
    }
}
