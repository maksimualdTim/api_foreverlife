<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Package;
use App\Models\Product;
use App\Support\FrontendPaths;

/**
 * Catalogue data shown on the public website pages; their texts, media and SEO
 * belong to the Next.js frontend.
 */
final class WebsiteContent
{
    /** Activity program letters and their public codes (PRO = B, ELITE = C). */
    private const PROGRAM_CODES = ['B' => 'pro', 'C' => 'elite'];

    /** Storefront region keys and the markets they price for. */
    private const MARKETS = ['uz' => 'UZ', 'kk' => 'KZ'];

    public function __construct(private readonly ShopCatalog $catalog) {}

    /** @return list<string> Slugs of every catalogue product, for the sitemap. */
    public function productSlugs(): array
    {
        return Product::query()->orderBy('id')->pluck('slug')->all();
    }

    /**
     * Compact product cards for the public pages, in the order of the given slugs.
     * Prices stay in conventional units; the page converts them for the visitor's region.
     *
     * @param  list<string>  $slugs
     * @return list<array{slug: string, url: string, name: string, subtitle: string, category: string, image: array<string, mixed>|null, offers: array<string, array{price: string, pv: string, stock: int}>}>
     */
    public function productCards(string $locale, array $slugs): array
    {
        $products = Product::query()->with(['regions', 'category'])->whereIn('slug', $slugs)->get()->keyBy('slug');
        $cards = [];

        foreach ($slugs as $slug) {
            $product = $products->get($slug);
            $translation = $product?->translations[$locale] ?? null;
            if ($translation === null) {
                continue;
            }

            $offers = [];
            foreach ($product->regions as $offer) {
                if (isset(self::MARKETS[$offer->region])) {
                    $offers[self::MARKETS[$offer->region]] = ['price' => (string) $offer->price, 'pv' => (string) $offer->pv, 'stock' => $offer->stock];
                }
            }

            $cards[] = [
                'slug' => $slug,
                'url' => FrontendPaths::product($locale, $slug),
                'name' => $translation['name'],
                'subtitle' => $translation['product_type'],
                'category' => $translation['category'],
                'image' => $this->catalog->image($product->gallery[0] ?? null),
                'offers' => $offers,
            ];
        }

        return $cards;
    }

    /**
     * Active activity programs (PRO, ELITE) for the business page.
     *
     * @return list<array{code: string, name: string, pv: string, periods: int, prices: array<string, string>}>
     */
    public function programs(): array
    {
        return Package::query()
            ->where('is_active', true)
            ->whereIn('program', array_keys(self::PROGRAM_CODES))
            ->orderBy('program')
            ->orderBy('id')
            ->get()
            ->unique('program')
            ->map(fn (Package $package): array => [
                'code' => (string) ($package->getAttribute('code') ?? self::PROGRAM_CODES[$package->program]),
                'name' => $package->name,
                'pv' => (string) $package->pv,
                'periods' => $package->activity_periods,
                'prices' => array_map('strval', $package->prices ?? []),
            ])
            ->values()
            ->all();
    }
}
