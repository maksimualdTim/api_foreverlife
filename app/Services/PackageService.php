<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\OrderItem;
use App\Models\Package;
use App\Models\PackageUpgradeRule;
use App\Models\PackageVariant;
use Brick\Math\BigDecimal;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

final class PackageService
{
    /** @param array<string, mixed> $data */
    public function save(Package $package, array $data): Package
    {
        $uploaded = [];
        $obsolete = [];
        try {
            DB::transaction(function () use ($package, $data, &$uploaded, &$obsolete): void {
                DB::select("SELECT pg_advisory_xact_lock(hashtextextended('commerce-catalog', 0))");
                if ($package->exists) {
                    Package::whereKey($package->id)->lockForUpdate()->firstOrFail();
                    $package->refresh();
                }
                $image = $this->image($data['image'] ?? null, $package->image_path, (bool) ($data['remove_image'] ?? false), $uploaded, $obsolete);
                $package->fill(collect($data)->only(['slug', 'name', 'description', 'program', 'pv', 'activity_periods', 'is_active'])->all());
                $package->prices = array_map(fn ($price): string => (string) BigDecimal::of((string) $price)->toScale(2), $data['prices']);
                $package->image_path = $image;
                $package->save();
                $retained = [];
                foreach ($data['variants'] as $index => $values) {
                    $variant = empty($values['id']) ? new PackageVariant(['package_id' => $package->id]) : $package->variants()->whereKey($values['id'])->lockForUpdate()->firstOrFail();
                    $productIds = array_column($values['products'], 'product_id');
                    if (count(array_unique($productIds)) !== count($productIds)) {
                        throw ValidationException::withMessages(['variants.'.$index.'.products' => __('commerce.requestInvalid')]);
                    }
                    $variant->fill(collect($values)->only(['name', 'description', 'is_active'])->all());
                    $variant->image_path = $this->image($values['image'] ?? null, $variant->image_path, (bool) ($values['remove_image'] ?? false), $uploaded, $obsolete);
                    $variant->save();
                    $retained[] = $variant->id;
                    $variant->products()->sync(collect($values['products'])->mapWithKeys(fn (array $product): array => [$product['product_id'] => ['quantity' => $product['quantity']]])->all());
                }
                $package->variants()->whereNotIn('id', $retained)->update(['is_active' => false]);
                DB::afterCommit(function () use ($obsolete): void {
                    foreach ($obsolete as $path) {
                        if (! OrderItem::referencingImage(Storage::disk('public')->url($path))->exists()) {
                            Storage::disk('public')->delete($path);
                        }
                    }
                });
            });
        } catch (Throwable $exception) {
            Storage::disk('public')->delete($uploaded);
            throw $exception;
        }

        return $package;
    }

    /** @param array<string,mixed> $data */
    public function saveRule(PackageUpgradeRule $rule, array $data): void
    {
        DB::transaction(function () use ($rule, $data): void {
            DB::select("SELECT pg_advisory_xact_lock(hashtextextended('commerce-catalog', 0))");
            $source = PackageVariant::with('package')->findOrFail($data['source_variant_id']);
            $target = PackageVariant::with('package')->findOrFail($data['target_variant_id']);
            $market = $data['market'];
            if ($source->package->program !== 'B' || $target->package->program !== 'C' || ! isset($source->package->prices[$market], $target->package->prices[$market])
                || BigDecimal::of($target->package->prices[$market])->isLessThan($source->package->prices[$market]) || BigDecimal::of($target->package->pv)->isLessThan($source->package->pv)) {
                throw ValidationException::withMessages(['target_variant_id' => __('commerce.routeInvalid')]);
            }
            if ($rule->exists) {
                PackageUpgradeRule::whereKey($rule->id)->lockForUpdate()->firstOrFail();
            }
            $rule->fill(collect($data)->except('products')->all())->save();
            $rule->products()->sync(collect($data['products'])->mapWithKeys(fn (array $product): array => [$product['product_id'] => ['quantity' => $product['quantity']]])->all());
        });
    }

    /** @param array<string> $uploaded
     * @param  array<string>  $obsolete
     */
    private function image(?UploadedFile $image, ?string $previous, bool $remove, array &$uploaded, array &$obsolete): ?string
    {
        if ($image !== null) {
            $path = $image->store('packages', 'public');
            if ($path === false) {
                throw new \RuntimeException('Could not store the package image.');
            }
            $uploaded[] = $path;
            if ($previous !== null) {
                $obsolete[] = $previous;
            }

            return $path;
        }
        if ($remove && $previous !== null) {
            $obsolete[] = $previous;

            return null;
        }

        return $previous;
    }
}
