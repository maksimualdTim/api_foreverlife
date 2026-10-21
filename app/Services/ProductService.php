<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductCategory;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

final class ProductService
{
    public function __construct(private readonly RichTextSanitizer $sanitizer) {}

    /**
     * @param  array<string, mixed>  $data
     * @param  array<UploadedFile>  $images
     */
    public function save(Product $product, array $data, array $images): Product
    {
        $previousGallery = $product->gallery ?? [];
        $retained = array_column($previousGallery, null, 'src');
        $gallery = array_map(fn (string $src): array => $retained[$src], $data['gallery']);
        $uploaded = [];

        try {
            foreach ($images as $image) {
                $path = $image->store('products', 'public');
                if ($path === false) {
                    throw new RuntimeException('Unable to store product image.');
                }
                $uploaded[] = $path;
                [$width, $height] = getimagesize($image->getPathname());
                $gallery[] = ['src' => Storage::disk('public')->url($path), 'srcset' => '', 'width' => $width, 'height' => $height, 'path' => $path];
            }
            $translations = $data['translations'];
            foreach ($translations as &$translation) {
                $translation['short_description'] = $this->sanitizer->clean($translation['short_description']);
                foreach ($translation['details'] as &$section) {
                    $section['content'] = $this->sanitizer->clean($section['content']);
                }
                unset($section);
            }
            unset($translation);

            DB::transaction(function () use ($product, $data, $gallery, $translations, $previousGallery): void {
                DB::select("SELECT pg_advisory_xact_lock(hashtextextended('commerce-catalog', 0))");
                $category = ProductCategory::query()->findOrFail($data['category_id']);
                foreach ($translations as $locale => &$translation) {
                    $translation['category'] = $category->name($locale);
                }
                unset($translation);
                $product->fill([
                    'slug' => $data['slug'],
                    'category_id' => $category->id,
                    'sku' => $data['sku'] ?? '',
                    'translations' => $translations,
                    'gallery' => $gallery,
                ])->save();
                foreach ($data['regions'] as $region => $values) {
                    $product->regions()->updateOrCreate(['region' => $region], $values);
                }
                DB::afterCommit(fn () => $this->deleteImages(array_filter($previousGallery, fn (array $image): bool => ! in_array($image['src'], array_column($gallery, 'src'), true))));
            });
        } catch (Throwable $exception) {
            Storage::disk('public')->delete($uploaded);
            throw $exception;
        }

        return $product;
    }

    public function delete(Product $product): void
    {
        $gallery = $product->gallery;
        DB::transaction(function () use ($product, $gallery): void {
            DB::select("SELECT pg_advisory_xact_lock(hashtextextended('commerce-catalog', 0))");
            $product->delete();
            DB::afterCommit(fn () => $this->deleteImages($gallery));
        });
    }

    /** @param array<array<string, mixed>> $gallery */
    private function deleteImages(array $gallery): void
    {
        foreach ($gallery as $image) {
            if (isset($image['path']) && str_starts_with($image['path'], 'products/') && ! OrderItem::referencingImage($image['src'])->exists()) {
                Storage::disk('public')->delete($image['path']);
            }
        }
    }
}
