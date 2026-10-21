<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Product;
use App\Models\ProductCategory;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/** Catalogue writes hold the `commerce-catalog` advisory lock like products and programs. */
final class ProductCategoryService
{
    /** @param array{slug: string, translations: array<string, array{name: string}>, sort_order: int, is_active: bool, image?: UploadedFile|null, remove_image?: bool} $data */
    public function save(ProductCategory $category, array $data): ProductCategory
    {
        $uploaded = null;
        $obsolete = null;

        try {
            $image = $data['image'] ?? null;
            if ($image instanceof UploadedFile) {
                $uploaded = $image->store('categories', 'public');
                if ($uploaded === false) {
                    throw new RuntimeException('Unable to store the category image.');
                }
            }

            DB::transaction(function () use ($category, $data, $uploaded, &$obsolete): void {
                DB::select("SELECT pg_advisory_xact_lock(hashtextextended('commerce-catalog', 0))");
                if ($category->exists) {
                    ProductCategory::query()->whereKey($category->id)->lockForUpdate()->firstOrFail();
                    $category->refresh();
                }
                $imagePath = $category->image_path;
                if ($uploaded !== null || ($data['remove_image'] ?? false)) {
                    $obsolete = $imagePath;
                    $imagePath = $uploaded;
                }
                $category->fill([
                    'slug' => $data['slug'],
                    'translations' => collect($data['translations'])->map(fn (array $translation): array => ['name' => trim($translation['name'])])->all(),
                    'sort_order' => (int) $data['sort_order'],
                    'is_active' => (bool) $data['is_active'],
                    'image_path' => $imagePath,
                ])->save();
            });
        } catch (Throwable $exception) {
            if (is_string($uploaded)) {
                Storage::disk('public')->delete($uploaded);
            }
            throw $exception;
        }

        if ($obsolete !== null) {
            Storage::disk('public')->delete($obsolete);
        }

        return $category;
    }

    public function delete(ProductCategory $category): void
    {
        $image = DB::transaction(function () use ($category): ?string {
            DB::select("SELECT pg_advisory_xact_lock(hashtextextended('commerce-catalog', 0))");
            if (Product::query()->where('category_id', $category->id)->exists()) {
                throw ValidationException::withMessages(['category' => __('commerce.categoryInUse')]);
            }
            $category->delete();

            return $category->image_path;
        });

        if ($image !== null) {
            Storage::disk('public')->delete($image);
        }
    }
}
