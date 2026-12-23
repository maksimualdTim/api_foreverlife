<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\UserStatus;
use App\Models\ActivityPeriod;
use App\Models\CartItem;
use App\Models\PackageEntitlement;
use App\Models\PackageUpgradeRule;
use App\Models\PackageVariant;
use App\Models\PaymentSetting;
use App\Models\Product;
use App\Models\ProductRegion;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

final class CartService
{
    public function __construct(private readonly ActivityPeriodService $periods) {}

    public function authorize(User $user): void
    {
        if (! $user->isPartner() || $user->status !== UserStatus::Active || $user->banned_at !== null) {
            throw new AuthorizationException;
        }
    }

    /** @param array<string, mixed> $data */
    public function add(User $user, array $data): CartItem
    {
        $this->authorize($user);

        return DB::transaction(function () use ($user, $data): CartItem {
            User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $type = $data['type'];
            $attributes = ['type' => $type, 'product_id' => null, 'package_variant_id' => null, 'upgrade_rule_id' => null, 'entitlement_id' => null];
            $quantity = (int) ($data['quantity'] ?? 1);
            if ($quantity < 1 || $quantity > 10000) {
                $this->invalid('quantity', 'quantityInvalid');
            }
            if ($type === 'product_purchase') {
                $product = Product::findOrFail($data['product_id']);
                $key = 'product:'.$product->id;
                $attributes['product_id'] = $product->id;
            } elseif ($type === 'package_purchase') {
                $variant = PackageVariant::with('package')->where('is_active', true)->findOrFail($data['package_variant_id']);
                if (! $variant->package->is_active || ! isset($variant->package->prices[$user->shoppingMarket()]) || $quantity !== 1) {
                    $this->invalid('package_variant_id', 'packageUnavailable');
                }
                $key = 'package:'.$variant->id;
                $attributes['package_variant_id'] = $variant->id;
            } elseif ($type === 'package_upgrade') {
                [$rule, $entitlement] = $this->upgrade($user, (int) $data['upgrade_rule_id'], (int) $data['entitlement_id']);
                $key = 'upgrade:'.$entitlement->id;
                $attributes['upgrade_rule_id'] = $rule->id;
                $attributes['entitlement_id'] = $entitlement->id;
                $quantity = 1;
            } else {
                $this->invalid('type', 'requestInvalid');
            }
            $existing = CartItem::where('user_id', $user->id)->where('line_key', $key)->first();
            if ($existing !== null && $type === 'product_purchase') {
                $quantity += $existing->quantity;
            }
            if ($quantity > 10000 || ($existing === null && CartItem::where('user_id', $user->id)->count() >= 100)) {
                $this->invalid('quantity', 'quantityInvalid');
            }

            return CartItem::updateOrCreate(['user_id' => $user->id, 'line_key' => $key], [...$attributes, 'quantity' => $quantity]);
        });
    }

    /** @return array{0: PackageUpgradeRule, 1: PackageEntitlement} */
    public function upgrade(User $user, int $ruleId, int $entitlementId, bool $lock = false, ?CarbonImmutable $purchasedAt = null): array
    {
        $rule = PackageUpgradeRule::with(['sourceVariant.package', 'targetVariant.package', 'products'])->where('market', $user->shoppingMarket())->where('is_active', true)->when($lock, fn ($query) => $query->lockForUpdate())->findOrFail($ruleId);
        $entitlement = PackageEntitlement::with('startPeriod')->where('user_id', $user->id)->when($lock, fn ($query) => $query->lockForUpdate())->findOrFail($entitlementId);
        $purchasedAt ??= CarbonImmutable::now();
        if ($entitlement->program !== 'B' || $entitlement->upgrade_item_id !== null || $entitlement->expires_at->lessThanOrEqualTo($purchasedAt)
            || ! $this->ruleCovers($rule, $entitlement) || $rule->sourceVariant->package->program !== 'B'
            || $rule->targetVariant->package->program !== 'C' || ! $rule->targetVariant->is_active || ! $rule->targetVariant->package->is_active
            || $this->periods->programExpiration($entitlement->created_at, $rule->targetVariant->package->activity_periods)->lessThanOrEqualTo($purchasedAt)) {
            $this->invalid('upgrade_rule_id', 'upgradeInvalid');
        }

        return [$rule, $entitlement];
    }

    /** A Pro package from the legacy system has no variant: it follows the rules opened to legacy packages. */
    private function ruleCovers(PackageUpgradeRule $rule, PackageEntitlement $entitlement): bool
    {
        return $entitlement->isLegacy() ? $rule->allows_legacy : $entitlement->package_variant_id === $rule->source_variant_id;
    }

    /** @return Collection<int, CartItem> */
    public function items(User $user, bool $lock = false): Collection
    {
        return CartItem::with(['product', 'variant.package', 'variant.products', 'upgradeRule.sourceVariant.package', 'upgradeRule.targetVariant.package', 'upgradeRule.products', 'entitlement.startPeriod'])
            ->where('user_id', $user->id)->orderBy('id')->when($lock, fn ($query) => $query->lockForUpdate())->get();
    }

    /**
     * The same server quote is used by the storefront and final checkout.
     * Catalog prices are conventional units. Currency conversion is display-only.
     *
     * @param  Collection<int, CartItem>|null  $items
     * @return array<string, mixed>
     */
    public function quote(User $user, ?Collection $items = null, bool $lock = false, ?ActivityPeriod $period = null, ?CarbonImmutable $purchasedAt = null): array
    {
        $items ??= $this->items($user);
        $market = $user->shoppingMarket() === 'KZ' ? 'kk' : 'uz';
        $settings = PaymentSetting::findOrFail(1);
        $rate = BigDecimal::of($user->shoppingMarket() === 'KZ' ? $settings->usd_kzt_rate : $settings->usd_uzs_rate);
        if ($rate->isLessThanOrEqualTo('0')) {
            $this->invalid('wallet', 'rateUnavailable');
        }
        $productIds = [];
        foreach ($items as $item) {
            $productIds = [...$productIds, ...match ($item->type) {
                'product_purchase' => [$item->product_id],
                'package_purchase' => $item->variant?->products->modelKeys() ?? [],
                'package_upgrade' => $item->upgradeRule?->products->modelKeys() ?? [],
                default => [],
            }];
        }
        $offers = ProductRegion::with('product')->where('region', $market)->whereIn('product_id', array_unique($productIds))->orderBy('product_id')
            ->when($lock, fn ($query) => $query->lockForUpdate())->get()->keyBy('product_id');
        $lines = [];
        $original = BigDecimal::zero();
        $total = BigDecimal::zero();
        $pv = BigDecimal::zero();
        $stock = [];
        foreach ($items as $item) {
            try {
                $snapshot = [];
                $entitlement = null;
                if ($item->type === 'product_purchase') {
                    $offer = $offers->get($item->product_id);
                    if ($offer === null) {
                        $this->invalid('items', 'productUnavailable');
                    }
                    $product = $offer->product;
                    $name = $product->translations[app()->getLocale()]['name'] ?? $product->translations['ru']['name'] ?? $product->slug;
                    $price = BigDecimal::of($offer->price);
                    $unitPv = BigDecimal::of($offer->pv);
                    $composition = [$product->id => $item->quantity];
                    $image = $product->gallery[0]['src'] ?? null;
                    $sku = $product->sku;
                    $snapshot = ['slug' => $product->slug, 'translations' => $product->translations, 'gallery' => $product->gallery];
                } else {
                    if ($item->type === 'package_upgrade') {
                        [$rule, $entitlement] = $this->upgrade($user, $item->upgrade_rule_id, $item->entitlement_id, $lock, $purchasedAt);
                        $variant = $rule->targetVariant;
                        $source = $rule->sourceVariant->package;
                        if (! isset($source->prices[$user->shoppingMarket()])) {
                            $this->invalid('items', 'packageUnavailable');
                        }
                        $price = BigDecimal::of($variant->package->prices[$user->shoppingMarket()] ?? '0')->minus($source->prices[$user->shoppingMarket()]);
                        $configuration = $entitlement->isLegacy() ? ['program' => $source->program, 'name' => $source->name, 'pv' => $source->pv] : $entitlement->configuration;
                        $unitPv = BigDecimal::of($variant->package->pv)->minus($configuration['pv']);
                        $composition = $rule->products->mapWithKeys(fn ($product): array => [$product->id => (int) $product->pivot->quantity])->all();
                        $snapshot = ['source' => $configuration, 'source_price' => $source->prices[$user->shoppingMarket()], 'source_variant_id' => $rule->source_variant_id,
                            'pricing_rule' => 'current_catalog', 'rule_id' => $rule->id, 'entitlement_id' => $entitlement->id,
                            'original_start' => $entitlement->created_at->toISOString(), 'previous_expiration' => $entitlement->expires_at->toISOString()];
                    } else {
                        $variant = $item->variant;
                        if ($variant === null || ! $variant->is_active || ! $variant->package->is_active) {
                            $this->invalid('items', 'packageUnavailable');
                        }
                        $price = BigDecimal::of($variant->package->prices[$user->shoppingMarket()] ?? '0');
                        $unitPv = BigDecimal::of($variant->package->pv);
                        $composition = $variant->products->mapWithKeys(fn ($product): array => [$product->id => (int) $product->pivot->quantity])->all();
                        if ($composition === []) {
                            $this->invalid('items', 'itemsEmpty');
                        }
                    }
                    $package = $variant->package;
                    if (! isset($package->prices[$user->shoppingMarket()]) || $price->isNegative() || $unitPv->isNegative()) {
                        $this->invalid('items', 'upgradeInvalid');
                    }
                    $name = $package->name.' / '.$variant->name;
                    $sku = 'PACKAGE-'.$package->id;
                    $imagePath = $variant->image_path ?? $package->image_path;
                    $image = $imagePath === null ? null : Storage::disk('public')->url($imagePath);
                    $start = $entitlement?->created_at ?? $purchasedAt ?? CarbonImmutable::now();
                    $snapshot = [...$snapshot, 'package_id' => $package->id, 'name' => $package->name, 'description' => $package->description,
                        'variant_id' => $variant->id, 'variant' => $variant->name, 'program' => $package->program, 'pv' => $package->pv,
                        'target_price' => $package->prices[$user->shoppingMarket()], 'activity_periods' => $package->activity_periods,
                        'expires_at' => $this->periods->programExpiration($start, $package->activity_periods)->toISOString()];
                }
                $contents = [];
                foreach ($composition as $productId => $quantity) {
                    $offer = $offers->get($productId);
                    if ($offer === null) {
                        $this->invalid('items', 'productUnavailable');
                    }
                    $stock[$productId] = ($stock[$productId] ?? 0) + $quantity;
                    $product = $offer->product;
                    $contents[] = ['product_id' => $product->id, 'name' => $product->translations[app()->getLocale()]['name'] ?? $product->translations['ru']['name'] ?? $product->slug,
                        'sku' => $product->sku, 'quantity' => $quantity, 'image' => $product->gallery[0]['src'] ?? null,
                        'price_units' => $offer->price, 'original_price' => (string) BigDecimal::of($offer->price)->multipliedBy($rate)->toScale(2, RoundingMode::HalfUp), 'pv' => (string) $offer->pv];
                }
                $lineTotal = $price->multipliedBy($item->quantity)->toScale(2);
                $originalLine = $lineTotal->multipliedBy($rate)->toScale(2, RoundingMode::HalfUp);
                $originalUnit = $price->multipliedBy($rate)->toScale(2, RoundingMode::HalfUp);
                $snapshot = [...$snapshot, 'price_unit' => 'conventional', 'original_line_total' => (string) $originalLine];
                $linePv = $unitPv->multipliedBy($item->quantity);
                $original = $original->plus($originalLine);
                $total = $total->plus($lineTotal);
                $pv = $pv->plus($linePv);
                $lines[] = ['cart_id' => $item->id, 'type' => $item->type, 'product_id' => $item->product_id,
                    'package_variant_id' => $item->type === 'product_purchase' ? null : $variant->id, 'name' => $name, 'sku' => $sku, 'image' => $image,
                    'quantity' => $item->quantity, 'original_price' => (string) $originalUnit, 'original_line_total' => (string) $originalLine, 'converted_price' => (string) $price->toScale(6),
                    'unit_price' => (string) $price->toScale(2), 'line_total' => (string) $lineTotal,
                    'pv' => (string) $unitPv->toScale(2), 'line_pv' => (string) $linePv->toScale(2), 'snapshot' => $snapshot, 'contents' => $contents, 'available' => true];
            } catch (ValidationException|ModelNotFoundException $exception) {
                if ($lock) {
                    throw $exception;
                }
                $lines[] = ['cart_id' => $item->id, 'name' => $item->product?->translations[app()->getLocale()]['name'] ?? $item->variant?->name ?? __('commerce.unavailable'),
                    'type' => $item->type, 'quantity' => $item->quantity, 'image' => $item->product?->gallery[0]['src'] ?? null, 'available' => false, 'error' => $exception instanceof ValidationException ? collect($exception->errors())->flatten()->first() : __('commerce.actionUnavailable')];
            }
        }
        foreach ($stock as $productId => $quantity) {
            if ($offers->get($productId)->stock < $quantity) {
                if ($lock) {
                    $this->invalid('items', 'stockInsufficient');
                }
                foreach ($lines as &$line) {
                    if (in_array($productId, array_column($line['contents'] ?? [], 'product_id'), true)) {
                        $line['available'] = false;
                        $line['error'] = __('commerce.stockInsufficient');
                    }
                }
                unset($line);
            }
        }

        return ['lines' => $lines, 'original_total' => (string) $original->toScale(2), 'total' => (string) $total->toScale(2),
            'pv' => (string) $pv->toScale(2), 'quantity' => array_sum(array_column($lines, 'quantity')), 'exchange_rate' => (string) $rate,
            'currency' => $user->shoppingMarket() === 'KZ' ? 'KZT' : 'UZS', 'stock' => $stock,
            'available' => $lines !== [] && ! in_array(false, array_column($lines, 'available'), true),
            'has_upgrade' => in_array('package_upgrade', array_column($lines, 'type'), true)];
    }

    private function invalid(string $key, string $message): never
    {
        throw ValidationException::withMessages([$key => __('commerce.'.$message)]);
    }
}
