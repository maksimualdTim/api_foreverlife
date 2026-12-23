<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\Storefront\CheckoutRequest;
use App\Http\Resources\OrderResource;
use App\Models\CartItem;
use App\Models\District;
use App\Models\Favorite;
use App\Models\Order;
use App\Models\Package;
use App\Models\PackageEntitlement;
use App\Models\PackageUpgradeRule;
use App\Models\Product;
use App\Models\Region;
use App\Models\User;
use App\Services\CartService;
use App\Services\OrderService;
use App\Services\ShopCatalog;
use App\Services\ShoppingIntentService;
use App\Services\ShoppingRegion;
use App\Support\FrontendPaths;
use App\Support\MediaUrl;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Cart, favorites, checkout, confirmation, program upgrades and guests' shopping intents. */
final class StorefrontController extends Controller
{
    public function __construct(private readonly CartService $cart, private readonly ShoppingIntentService $intents, private readonly ShopCatalog $catalog, private readonly ShoppingRegion $regions) {}

    /**
     * A guest's add-to-cart or favorite waits in the workflow session and is
     * replayed when the guest signs in or registers.
     */
    public function intent(Request $request, string $locale): JsonResponse
    {
        $request->validate(['action' => ['required', 'in:cart,favorites']]);
        $data = $this->actionData($request);
        $data['action'] = $request->input('action');
        if ($request->user() === null) {
            $this->intents->remember($request, $data, $locale);

            return response()->json(['status' => 'remembered', 'intent' => $data]);
        }

        return response()->json(['status' => 'authenticated', 'intent' => $data]);
    }

    public function cart(Request $request, string $locale): JsonResponse
    {
        $this->cart->authorize($request->user());

        return $this->page($request, ['quote' => $this->presentQuote($this->cart->quote($request->user()), $locale)]);
    }

    public function add(Request $request, string $locale): JsonResponse
    {
        $this->cart->add($request->user(), $this->actionData($request));

        return response()->json(['status' => 'added', 'url' => FrontendPaths::cart($locale), 'cartCount' => $this->cartCount($request)]);
    }

    public function updateCart(Request $request, string $locale, CartItem $item): JsonResponse
    {
        $this->cart->authorize($request->user());
        abort_unless($item->user_id === $request->user()->id, 404);
        $data = $request->validate(['quantity' => ['required', 'integer', 'min:0', 'max:10000']]);
        if ($item->type !== 'product_purchase' && (int) $data['quantity'] > 1) {
            throw ValidationException::withMessages(['quantity' => __('commerce.quantityInvalid')]);
        }
        DB::transaction(function () use ($request, $item, $data): void {
            User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            $item = CartItem::whereKey($item->id)->lockForUpdate()->firstOrFail();
            if ((int) $data['quantity'] === 0) {
                $item->delete();
            } else {
                $item->update(['quantity' => (int) $data['quantity']]);
            }
        });

        return response()->json(['updated' => true, 'cartCount' => $this->cartCount($request)]);
    }

    public function favorites(Request $request, string $locale): JsonResponse
    {
        $this->cart->authorize($request->user());
        $market = $request->user()->shoppingMarket();
        $favorites = Favorite::query()->where('user_id', $request->user()->id)->orderByDesc('id')->paginate(24);
        $products = Product::query()->with('regions')->whereIn('id', $favorites->pluck('product_id')->filter())->get()->keyBy('id');
        $programs = Package::query()->programs()->where('is_active', true)->whereIn('id', $favorites->pluck('package_id')->filter())->get()->keyBy('id');
        $cards = [];
        foreach ($favorites as $favorite) {
            if ($favorite->product_id !== null && $products->has($favorite->product_id)) {
                $cards[] = ['kind' => 'product', ...$this->catalog->productCard($products->get($favorite->product_id), $locale, $market, [$favorite->product_id])];
            } elseif ($favorite->package_id !== null && $programs->has($favorite->package_id)) {
                $cards[] = ['kind' => 'program', ...$this->catalog->program($programs->get($favorite->package_id), $locale, $market)];
            }
        }

        $pageUrl = fn (int $page): string => FrontendPaths::favorites($locale).($page > 1 ? '?page='.$page : '');

        return $this->page($request, ['cards' => $cards,
            'pagination' => ['previous' => $favorites->onFirstPage() ? null : $pageUrl($favorites->currentPage() - 1),
                'next' => $favorites->hasMorePages() ? $pageUrl($favorites->currentPage() + 1) : null,
                'current' => $favorites->currentPage(), 'last' => $favorites->lastPage()]]);
    }

    public function favorite(Request $request, string $locale): JsonResponse
    {
        $data = $this->actionData($request);
        $favoriteData = $request->validate(['favorite' => ['sometimes', 'boolean']]);
        $favorite = $this->intents->favorite($request, [...$data, ...$favoriteData]);

        return response()->json(['url' => FrontendPaths::favorites($locale), 'favorite' => $favorite]);
    }

    public function checkout(Request $request, string $locale): JsonResponse
    {
        $this->cart->authorize($request->user());
        $quote = $this->cart->quote($request->user());
        if (! $quote['available']) {
            throw ValidationException::withMessages(['items' => __('commerce.cartUnavailable')]);
        }

        return $this->page($request, [
            'quote' => $this->presentQuote($quote, $locale),
            'regions' => Region::query()->where('country', $request->user()->shoppingMarket())->orderBy('name')->get(['id', 'name']),
            'wallets' => ['regular_balance' => (string) $request->user()->balance, 'gift_balance' => (string) $request->user()->gift_balance],
            'idempotencyKey' => (string) Str::uuid(),
        ]);
    }

    /** Districts of one region of the buyer's country, for the delivery form. */
    public function districts(Request $request, string $locale, Region $region): JsonResponse
    {
        abort_unless($region->country === $request->user()->shoppingMarket(), 404);

        return response()->json(['districts' => District::query()->where('region_id', $region->id)->orderBy('name')->get(['id', 'name'])]);
    }

    public function store(CheckoutRequest $request, string $locale, OrderService $orders): JsonResponse
    {
        $order = $orders->checkout($request->user(), $request->validated());

        return response()->json([
            'order' => OrderResource::make($order->load('items'))->resolve($request),
            'confirmationUrl' => FrontendPaths::confirmation($locale, $order->public_id),
        ], 201);
    }

    public function confirmation(Request $request, string $locale, Order $order): JsonResponse
    {
        abort_unless($order->user_id === $request->user()->id, 404);
        $order->load('items');
        $programLabels = array_flip(Package::PROGRAMS);

        return $this->page($request, ['order' => [
            'publicId' => $order->public_id,
            'status' => $order->status,
            'wallet' => $order->wallet,
            'total' => (string) $order->total,
            'localTotal' => (string) $order->original_total,
            'currency' => $order->currency,
            'points' => (string) $order->pv,
            'deliveryMethod' => $order->delivery_method,
            'delivery' => array_values(array_filter([$order->delivery_snapshot['region'] ?? null, $order->delivery_snapshot['district'] ?? null, $order->delivery_snapshot['address'] ?? null, $order->delivery_snapshot['postal_code'] ?? null])),
            'url' => FrontendPaths::officeOrder($order->public_id),
            'items' => $order->items->map(fn ($item): array => [
                'id' => $item->id, 'type' => $item->type, 'name' => $item->name, 'image' => MediaUrl::absolute($item->image ?? ($item->contents[0]['image'] ?? null)), 'quantity' => $item->quantity,
                'unitPrice' => (string) $item->original_price, 'unitsTotal' => (string) $item->line_total, 'points' => (string) $item->pv,
                'program' => isset($item->snapshot['program']) ? ['label' => strtoupper($programLabels[$item->snapshot['program']] ?? $item->snapshot['program']), 'months' => (int) ($item->snapshot['activity_periods'] ?? 0)] : null,
                'contents' => $item->type === 'product_purchase' ? [] : array_map(fn (array $content): array => ['name' => $content['name'], 'quantity' => (int) $content['quantity'], 'image' => MediaUrl::absolute($content['image'] ?? null)], $item->contents),
            ])->all(),
        ]]);
    }

    public function upgrades(Request $request, string $locale, Package $package): JsonResponse
    {
        $this->cart->authorize($request->user());
        $entitlements = PackageEntitlement::with('variant.package', 'startPeriod')->where('user_id', $request->user()->id)->where('program', 'B')->whereNull('upgrade_item_id')->where('expires_at', '>', now())->get();
        $options = [];
        foreach ($entitlements as $entitlement) {
            $rules = PackageUpgradeRule::with('products', 'targetVariant.package', 'sourceVariant.package')
                ->when($entitlement->isLegacy(), fn ($query) => $query->where('allows_legacy', true), fn ($query) => $query->where('source_variant_id', $entitlement->package_variant_id))
                ->where('market', $request->user()->shoppingMarket())->where('is_active', true)->whereHas('targetVariant', fn ($query) => $query->where('is_active', true)->where('package_id', $package->id))->get();
            foreach ($rules as $rule) {
                try {
                    $item = new CartItem(['type' => 'package_upgrade', 'upgrade_rule_id' => $rule->id, 'entitlement_id' => $entitlement->id, 'quantity' => 1]);
                    $line = $this->cart->quote($request->user(), collect([$item]))['lines'][0];
                    if ($line['available']) {
                        $options[] = ['ruleId' => $rule->id, 'entitlementId' => $entitlement->id, 'name' => $line['name'], 'image' => MediaUrl::absolute($line['image']),
                            'source' => trim(($line['snapshot']['source']['name'] ?? '').' / '.($line['snapshot']['source']['variant'] ?? ''), ' /'),
                            'unitsTotal' => $line['line_total'], 'localTotal' => $line['original_line_total'], 'points' => $line['line_pv'], 'expiresAt' => $line['snapshot']['expires_at'],
                            'contents' => array_map(fn (array $content): array => ['name' => $content['name'], 'quantity' => $content['quantity'], 'image' => MediaUrl::absolute($content['image'])], $line['contents'])];
                    }
                } catch (ValidationException) {
                    continue;
                }
            }
        }

        return $this->page($request, ['options' => $options, 'currency' => $request->user()->shoppingMarket() === 'KZ' ? 'KZT' : 'UZS',
            'program' => ['name' => $package->name, 'label' => strtoupper((string) ($package->code ?? $package->program)),
                'url' => $package->code !== null && $package->is_active ? FrontendPaths::program($locale, $package->code) : FrontendPaths::catalog($locale)]]);
    }

    /** @return array<string, mixed> */
    private function actionData(Request $request): array
    {
        $favorite = $request->input('action') === 'favorites' || $request->routeIs('store.favorites.store');

        return $request->validate(['type' => ['required', 'in:product_purchase,package_purchase,package_upgrade'],
            'product_id' => ['required_if:type,product_purchase', 'nullable', 'integer', 'exists:products,id'],
            'package_id' => [Rule::requiredIf($favorite && $request->input('type') === 'package_purchase'), 'nullable', 'integer', 'exists:packages,id'],
            'package_variant_id' => [Rule::requiredIf(! $favorite && $request->input('type') === 'package_purchase'), 'nullable', 'integer', 'exists:package_variants,id'],
            'upgrade_rule_id' => ['required_if:type,package_upgrade', 'nullable', 'integer', 'exists:package_upgrade_rules,id'],
            'entitlement_id' => ['required_if:type,package_upgrade', 'nullable', 'integer', 'exists:package_entitlements,id'],
            'quantity' => ['sometimes', 'integer', 'min:1', 'max:10000']]);
    }

    /**
     * The cart quote reduced to what the pages show: local-currency prices
     * (original_*), the wallet amount in conventional units and points.
     *
     * @param  array<string, mixed>  $quote
     * @return array<string, mixed>
     */
    private function presentQuote(array $quote, string $locale): array
    {
        $programLabels = array_flip(Package::PROGRAMS);

        return [
            'lines' => array_map(fn (array $line): array => [
                'id' => $line['cart_id'],
                'type' => $line['type'],
                'name' => $line['name'],
                // Programs without their own photo show their first product.
                'image' => MediaUrl::absolute($line['image'] ?? ($line['contents'][0]['image'] ?? null)),
                'quantity' => $line['quantity'],
                'available' => $line['available'],
                'error' => $line['error'] ?? null,
                'unitPrice' => $line['original_price'] ?? null,
                'lineTotal' => $line['original_line_total'] ?? null,
                'unitsTotal' => $line['line_total'] ?? null,
                'points' => $line['pv'] ?? null,
                'linePoints' => $line['line_pv'] ?? null,
                'url' => isset($line['snapshot']['slug']) ? FrontendPaths::product($locale, $line['snapshot']['slug']) : null,
                'program' => isset($line['snapshot']['program']) ? ['label' => strtoupper($programLabels[$line['snapshot']['program']] ?? $line['snapshot']['program']),
                    'variant' => $line['snapshot']['variant'] ?? null, 'months' => (int) ($line['snapshot']['activity_periods'] ?? 0), 'points' => (string) ($line['snapshot']['pv'] ?? '0')] : null,
                'contents' => $line['type'] === 'product_purchase' ? [] : array_map(fn (array $content): array => ['name' => $content['name'], 'quantity' => $content['quantity'], 'image' => MediaUrl::absolute($content['image'])], $line['contents'] ?? []),
            ], $quote['lines']),
            'total' => $quote['total'],
            'localTotal' => $quote['original_total'],
            'points' => $quote['pv'],
            'quantity' => $quote['quantity'],
            'currency' => $quote['currency'],
            'rate' => $quote['exchange_rate'],
            'available' => $quote['available'],
            'hasUpgrade' => $quote['has_upgrade'],
        ];
    }

    /**
     * @param  array<string, mixed>  $props
     */
    private function page(Request $request, array $props): JsonResponse
    {
        return response()->json([...$props, 'region' => $this->regions->present($request)])
            ->header('X-Robots-Tag', 'noindex');
    }

    private function cartCount(Request $request): int
    {
        return (int) CartItem::query()->where('user_id', $request->user()->id)->sum('quantity');
    }
}
