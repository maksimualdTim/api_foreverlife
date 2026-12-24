<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Favorite;
use App\Models\Package;
use App\Models\PackageVariant;
use App\Models\PaymentSetting;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductRegion;
use App\Models\User;
use App\Support\FrontendPaths;
use App\Support\MediaUrl;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\CursorPaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;

/**
 * Builds the props of the shop pages. Catalogue prices are stored in
 * conventional units (у.е.) and shown in the visitor's currency with the
 * internal rate, exactly like StorefrontPricing; points come from the offer
 * of the visitor's market.
 */
final class ShopCatalog
{
    /** @var array<string, BigDecimal|null> Rates of the current request (the service may outlive it). */
    private array $rates = [];

    private ?object $ratesRequest = null;

    public function __construct(private readonly CartService $cart) {}

    /** product_regions.region of a market (UZ → uz, KZ → kk). */
    public static function offerRegion(string $market): string
    {
        return $market === 'KZ' ? 'kk' : 'uz';
    }

    /** Local-currency amount ("123400.00") or null while the rate is not configured. */
    public function localPrice(string $units, string $market): ?string
    {
        if ($this->ratesRequest !== request()) {
            $this->rates = [];
            $this->ratesRequest = request();
        }
        if (! array_key_exists($market, $this->rates)) {
            $settings = PaymentSetting::query()->find(1);
            $rate = $settings === null ? BigDecimal::zero() : BigDecimal::of((string) ($market === 'KZ' ? $settings->usd_kzt_rate : $settings->usd_uzs_rate));
            $this->rates[$market] = $rate->isPositive() ? $rate : null;
        }
        $rate = $this->rates[$market];

        return $rate === null ? null : (string) BigDecimal::of($units)->multipliedBy($rate)->toScale(2, RoundingMode::HalfUp);
    }

    /** @return array{products: list<int>, packages: list<int>} */
    public function favorites(?User $user): array
    {
        if ($user === null) {
            return ['products' => [], 'packages' => []];
        }
        $favorites = Favorite::query()->where('user_id', $user->id)->get(['product_id', 'package_id']);

        return ['products' => $favorites->pluck('product_id')->filter()->map(fn ($id): int => (int) $id)->values()->all(),
            'packages' => $favorites->pluck('package_id')->filter()->map(fn ($id): int => (int) $id)->values()->all()];
    }

    /**
     * @param  list<int>  $favoriteProducts
     * @return array<string, mixed>
     */
    public function productCard(Product $product, string $locale, string $market, array $favoriteProducts = []): array
    {
        $offer = $this->offer($product, $market);
        $translation = $this->translation($product, $locale);

        return [
            'id' => $product->id,
            'slug' => $product->slug,
            'name' => $translation['name'] ?? $product->slug,
            'subtitle' => $translation['product_type'] ?? '',
            'image' => $this->image($product->gallery[0] ?? null),
            'price' => $offer === null ? null : $this->localPrice((string) $offer->price, $market),
            'points' => $offer === null ? null : (string) $offer->pv,
            'available' => $offer !== null,
            'inStock' => $offer !== null && $offer->stock > 0,
            'favorited' => in_array($product->id, $favoriteProducts, true),
            'url' => FrontendPaths::product($locale, $product->slug),
        ];
    }

    /**
     * @param  list<int>  $favoriteProducts
     * @return array<string, mixed>
     */
    public function productDetails(Product $product, string $locale, string $market, array $favoriteProducts = []): array
    {
        $offer = $this->offer($product, $market);
        $translation = $this->translation($product, $locale);

        return [
            ...$this->productCard($product, $locale, $market, $favoriteProducts),
            'sku' => $product->sku,
            'category' => ['slug' => $product->category->slug, 'name' => $product->category->name($locale),
                'url' => FrontendPaths::category($locale, $product->category->slug)],
            'description' => $translation['short_description'] ?? '',
            'sections' => array_map(fn (array $section): array => $this->section($section), $translation['details'] ?? []),
            'images' => array_values(array_filter(array_map(fn (mixed $image): ?array => is_array($image) ? $this->image($image) : null, $product->gallery ?? []))),
            'stock' => $offer?->stock ?? 0,
        ];
    }

    /**
     * @param  list<int>  $favorites
     * @return CursorPaginator<int, array<string, mixed>>
     */
    public function productListing(string $locale, string $market, ?ProductCategory $category, string $query, array $favorites): CursorPaginator
    {
        return Product::query()->with('regions')
            ->when($category, fn (Builder $products) => $products->where('category_id', $category->id),
                fn (Builder $products) => $products->whereHas('category', fn (Builder $categories) => $categories->where('is_active', true)))
            ->when($query !== '', function (Builder $products) use ($locale, $query): void {
                $pattern = '%'.addcslashes($query, '\\%_').'%';
                $products->where(fn (Builder $search) => $search->whereRaw("translations->'".$locale."'->>'name' ILIKE ?", [$pattern])->orWhere('sku', 'ilike', $pattern));
            })
            ->orderBy('id')->cursorPaginate(12)->withQueryString()
            ->through(fn (Product $product): array => $this->productCard($product, $locale, $market, $favorites));
    }

    /** @return list<array<string, mixed>> Active programs, PRO first. */
    public function programs(string $locale, string $market): array
    {
        return Package::query()->programs()->where('is_active', true)->get()
            ->map(fn (Package $package): array => $this->program($package, $locale, $market))->values()->all();
    }

    /** @return array<string, mixed> */
    public function program(Package $package, string $locale, string $market): array
    {
        return [
            'id' => $package->id,
            'code' => $package->code,
            'label' => strtoupper((string) $package->code),
            'slug' => $package->slug,
            'name' => $package->name,
            'description' => $package->description,
            'points' => (string) $package->pv,
            'months' => $package->activity_periods,
            'price' => isset($package->prices[$market]) ? $this->localPrice((string) $package->prices[$market], $market) : null,
            'url' => FrontendPaths::program($locale, (string) $package->code),
        ];
    }

    /** @return array<string, mixed> */
    public function variantCard(PackageVariant $variant, Package $package, string $locale): array
    {
        return [
            'id' => $variant->id,
            'name' => $variant->name,
            'description' => $variant->description,
            'image' => $this->variantImage($variant, $package),
            'url' => FrontendPaths::variant($locale, (string) $package->code, $variant->id),
        ];
    }

    /** @return array<string, mixed> */
    public function variantDetails(PackageVariant $variant, Package $package, string $locale, string $market): array
    {
        $region = self::offerRegion($market);
        $contents = $variant->products->map(function (Product $product) use ($locale, $region): array {
            $offer = $product->regions->firstWhere('region', $region);

            return ['id' => $product->id, 'name' => $this->translation($product, $locale)['name'] ?? $product->slug, 'quantity' => (int) $product->pivot->quantity,
                'image' => $this->image($product->gallery[0] ?? null), 'url' => FrontendPaths::product($locale, $product->slug),
                'inStock' => $offer !== null && $offer->stock >= (int) $product->pivot->quantity];
        })->values();

        return [
            ...$this->variantCard($variant, $package, $locale),
            'contents' => $contents->all(),
            'price' => isset($package->prices[$market]) ? $this->localPrice((string) $package->prices[$market], $market) : null,
            'available' => isset($package->prices[$market]) && $contents->isNotEmpty() && $contents->every(fn (array $line): bool => $line['inStock']),
        ];
    }

    /** @return list<array{slug: string, name: string, image: array<string, mixed>|null, url: string}> Active categories in admin order. */
    public function categories(string $locale): array
    {
        $categories = ProductCategory::query()->where('is_active', true)->ordered()->get();
        $covers = Product::query()->whereIn('category_id', $categories->modelKeys())->orderBy('id')->get(['id', 'category_id', 'gallery'])
            ->unique('category_id')->keyBy('category_id');

        return $categories->map(fn (ProductCategory $category): array => [
            'slug' => $category->slug,
            'name' => $category->name($locale),
            'image' => $category->image_path !== null
                ? ['src' => $category->imageUrl(), 'width' => null, 'height' => null, 'srcset' => null]
                : $this->image($covers->get($category->id)?->gallery[0] ?? null),
            'url' => FrontendPaths::category($locale, $category->slug),
        ])->values()->all();
    }

    /**
     * @param  Collection<int, Product>  $products
     * @return list<array<string, mixed>>
     */
    public function productCards(Collection $products, string $locale, string $market, array $favoriteProducts = []): array
    {
        return $products->map(fn (Product $product): array => $this->productCard($product, $locale, $market, $favoriteProducts))->values()->all();
    }

    /** @return array{src: string, srcset: string|null, width: int|null, height: int|null}|null */
    public function image(?array $image): ?array
    {
        if (! is_array($image) || ! is_string($image['src'] ?? null) || $image['src'] === '') {
            return null;
        }

        return ['src' => MediaUrl::absolute($image['src']), 'srcset' => ($image['srcset'] ?? '') === '' ? null : MediaUrl::srcset($image['srcset']),
            'width' => isset($image['width']) ? (int) $image['width'] : null, 'height' => isset($image['height']) ? (int) $image['height'] : null];
    }

    /** @return array{src: string, srcset: string|null, width: int|null, height: int|null}|null */
    public function variantImage(?PackageVariant $variant, Package $package): ?array
    {
        $path = $variant?->image_path ?? $package->image_path;
        if ($path !== null) {
            return ['src' => Storage::disk('public')->url($path), 'srcset' => null, 'width' => null, 'height' => null];
        }

        return $this->image($variant?->products->first()?->gallery[0] ?? null);
    }

    /**
     * How the signed-in partner's running package changes the purchase of this one: Elite on a running Pro is sold only as
     * an upgrade, any other repeated package comes with a warning.
     *
     * @return array{upgradeOnly: bool, upgrade: array<string, mixed>|null, notice: array{type: string, message: string}|null}
     */
    public function purchaseTerms(?User $user, Package $package, PackageVariant $variant): array
    {
        if ($user === null || ! $this->canPurchase($user)) {
            return ['upgradeOnly' => false, 'upgrade' => null, 'notice' => null];
        }
        if (! $this->cart->requiresUpgrade($user, $package)) {
            return ['upgradeOnly' => false, 'upgrade' => null, 'notice' => $this->cart->packageNotice($user, $package)];
        }
        $line = $this->cart->upgradeLines($user, $package, $variant)[0] ?? null;

        return ['upgradeOnly' => true, 'upgrade' => $line === null ? null : $this->upgradeTerms($line), 'notice' => null];
    }

    /**
     * @param  array<string, mixed>  $line  A package_upgrade line of the cart quote.
     * @return array<string, mixed>
     */
    public function upgradeTerms(array $line): array
    {
        $source = $line['snapshot']['source'];

        return ['source' => trim(($source['name'] ?? '').' / '.($source['variant'] ?? ''), ' /'),
            'unitsTotal' => $line['line_total'], 'localTotal' => $line['original_line_total'], 'points' => $line['line_pv'], 'expiresAt' => $line['snapshot']['expires_at'],
            'contents' => array_map(fn (array $content): array => ['name' => $content['name'], 'quantity' => $content['quantity'], 'image' => MediaUrl::absolute($content['image'])], $line['contents'])];
    }

    /** Guests may start a purchase (they sign in first); signed-in accounts must be allowed to shop. */
    public function canPurchase(?User $user): bool
    {
        if ($user === null) {
            return true;
        }
        try {
            $this->cart->authorize($user);

            return true;
        } catch (AuthorizationException) {
            return false;
        }
    }

    /**
     * Schema.org BreadcrumbList from [name, url] pairs.
     *
     * @param  list<array{0: string, 1: string}>  $trail
     * @return array<string, mixed>
     */
    public function breadcrumbs(array $trail): array
    {
        return ['@context' => 'https://schema.org', '@type' => 'BreadcrumbList', 'itemListElement' => array_map(
            fn (array $crumb, int $index): array => ['@type' => 'ListItem', 'position' => $index + 1, 'name' => $crumb[0], 'item' => $crumb[1]],
            $trail, array_keys($trail),
        )];
    }

    private function offer(Product $product, string $market): ?ProductRegion
    {
        return $product->regions->firstWhere('region', self::offerRegion($market));
    }

    /** @return array<string, mixed> */
    private function translation(Product $product, string $locale): array
    {
        return $product->translations[$locale] ?? $product->translations['ru'] ?? [];
    }

    /**
     * A section whose paragraphs are all «Label: value» (the notes pyramid,
     * characteristics) also gets structured rows; the HTML is kept as is.
     *
     * @param  array{title?: string, content?: string}  $section
     * @return array{title: string, content: string, rows: list<array{label: string, value: string}>|null, notes: bool}
     */
    private function section(array $section): array
    {
        $title = (string) ($section['title'] ?? '');
        $content = (string) ($section['content'] ?? '');
        $rows = null;
        $paragraphs = preg_match_all('#<p>(.*?)</p>#su', $content, $matches);
        if ($paragraphs >= 2 && trim((string) preg_replace('#<p>.*?</p>#su', '', $content)) === '') {
            $rows = [];
            foreach ($matches[1] as $paragraph) {
                $text = trim(html_entity_decode(strip_tags($paragraph), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                if (! preg_match('/^([^:]{1,60}):\s*(.+)$/su', $text, $parts)) {
                    $rows = null;
                    break;
                }
                $rows[] = ['label' => trim($parts[1]), 'value' => trim($parts[2])];
            }
        }

        return ['title' => $title, 'content' => $content, 'rows' => $rows,
            'notes' => $rows !== null && count($rows) <= 4 && preg_match('/нот|nota/iu', $title) === 1];
    }
}
