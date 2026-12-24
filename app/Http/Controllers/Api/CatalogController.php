<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Package;
use App\Models\PackageVariant;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Services\ShopCatalog;
use App\Services\ShoppingRegion;
use App\Support\FrontendPaths;
use Illuminate\Http\Request;

/** Public catalogue: programs, categories, product search and pages, priced for the visitor's market. */
final class CatalogController extends Controller
{
    public function __construct(private readonly ShopCatalog $catalog, private readonly ShoppingRegion $regions) {}

    /** @return array<string, mixed> */
    public function index(Request $request): array
    {
        $locale = app()->getLocale();

        return [
            'programs' => $this->catalog->programs($locale, $this->regions->forRequest($request)),
            'categories' => $this->catalog->categories($locale),
            'region' => $this->regions->present($request),
        ];
    }

    /** @return array<string, mixed> */
    public function products(Request $request): array
    {
        $input = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'category' => ['nullable', 'string', 'max:100'],
            'cursor' => ['nullable', 'string', 'max:4096'],
        ]);
        $query = trim($input['q'] ?? '');
        $slug = $input['category'] ?? null;
        $category = $slug === null ? null : ProductCategory::where('slug', $slug)->where('is_active', true)->firstOrFail();
        $locale = app()->getLocale();
        $market = $this->regions->forRequest($request);
        $favorites = $this->catalog->favorites($request->user())['products'];
        $products = $this->catalog->productListing($locale, $market, $category, $query, $favorites);

        return [
            'category' => $category === null ? null : ['slug' => $category->slug, 'name' => $category->name($locale), 'url' => FrontendPaths::category($locale, $category->slug)],
            'query' => $query,
            'products' => $products,
            'region' => $this->regions->present($request),
        ];
    }

    /** @return array<string, mixed> */
    public function product(Request $request, string $slug): array
    {
        $product = Product::with(['regions', 'category'])->where('slug', $slug)->firstOrFail();
        $locale = app()->getLocale();
        $market = $this->regions->forRequest($request);
        $favorites = $this->catalog->favorites($request->user())['products'];
        $related = Product::with('regions')->where('category_id', $product->category_id)->whereKeyNot($product->id)->orderBy('id')->limit(4)->get();

        return [
            'product' => $this->catalog->productDetails($product, $locale, $market, $favorites),
            'related' => $this->catalog->productCards($related, $locale, $market, $favorites),
            'region' => $this->regions->present($request),
        ];
    }

    /** @return array<string, mixed> */
    public function program(Request $request, string $program): array
    {
        $package = Package::programs()->where('code', $program)->where('is_active', true)->firstOrFail();
        $package->load(['variants' => fn ($variants) => $variants->where('is_active', true)->orderBy('id')->with('products')]);
        $locale = app()->getLocale();

        return [
            'program' => $this->catalog->program($package, $locale, $this->regions->forRequest($request)),
            'variants' => $package->variants->map(fn (PackageVariant $variant): array => $this->catalog->variantCard($variant, $package, $locale))->values()->all(),
            'upgradeUrl' => $program === 'elite' && $request->user() !== null && $this->catalog->canPurchase($request->user()) ? FrontendPaths::upgrades($locale, $package->slug) : null,
            'upgradePackage' => $program === 'elite' ? $package->slug : null,
            'region' => $this->regions->present($request),
        ];
    }

    /** @return array<string, mixed> */
    public function variant(Request $request, string $program, int $variant): array
    {
        $package = Package::programs()->where('code', $program)->where('is_active', true)->firstOrFail();
        $variant = $package->variants()->where('is_active', true)->with('products.regions')->findOrFail($variant);
        $market = $this->regions->forRequest($request);
        $locale = app()->getLocale();

        return [
            'program' => $this->catalog->program($package, $locale, $market),
            'variant' => $this->catalog->variantDetails($variant, $package, $locale, $market),
            'canPurchase' => $this->catalog->canPurchase($request->user()),
            ...$this->catalog->purchaseTerms($request->user(), $package, $variant),
            'region' => $this->regions->present($request),
        ];
    }

    /**
     * Where a former package page now lives: the program code and its active
     * sets, for the frontend's permanent redirects.
     *
     * @return array<string, mixed>
     */
    public function package(Package $package): array
    {
        abort_unless($package->code !== null && $package->is_active, 404);

        return ['code' => $package->code, 'variants' => $package->variants()->where('is_active', true)->pluck('id')];
    }
}
