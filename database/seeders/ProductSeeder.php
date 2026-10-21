<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Product;
use App\Models\ProductCategory;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class ProductSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function (): void {
            foreach (config('website.products') as $slug => $legacy) {
                if (Product::query()->where('slug', $slug)->exists()) {
                    continue;
                }
                $translations = [];
                foreach (config('website.locales') as $locale) {
                    $text = trans('website.products.'.$legacy['id'], [], $locale);
                    $translations[$locale] = [
                        'name' => $text['name'] ?? $legacy['name'],
                        'category' => trans('website.types.'.$legacy['type'], [], $locale),
                        'product_type' => $text['subtitle'],
                        'short_description' => $this->paragraphs($text['description']),
                        'details' => array_map(function (array $section) use ($locale): array {
                            $content = $this->paragraphs($section['text']);
                            foreach ($section['links'] as $number => $link) {
                                $content .= '<p><a href="'.e($link).'">'.e(trans('website.certificate', ['number' => $number + 1], $locale)).'</a></p>';
                            }

                            return ['title' => $section['title'], 'content' => $content];
                        }, $text['sections']),
                    ];
                }
                $product = Product::query()->create([
                    'slug' => $slug,
                    'category_id' => ProductCategory::query()->where('slug', $legacy['type'])->value('id')
                        ?? ProductCategory::factory()->create(['slug' => $legacy['type'], 'translations' => collect(config('website.locales'))->mapWithKeys(fn (string $locale): array => [$locale => ['name' => trans('website.types.'.$legacy['type'], [], $locale)]])->all()])->id,
                    'sku' => $legacy['sku'],
                    'translations' => $translations,
                    'gallery' => $legacy['images'],
                ]);
                foreach (['kk', 'uz'] as $region) {
                    $product->regions()->create(['region' => $region, 'price' => 0, 'pv' => 0, 'stock' => 0]);
                }
            }
        });
    }

    private function paragraphs(string $text): string
    {
        return implode('', array_map(fn (string $paragraph): string => '<p>'.e($paragraph).'</p>', array_filter(explode("\n", $text), fn (string $paragraph): bool => trim($paragraph) !== '')));
    }
}
