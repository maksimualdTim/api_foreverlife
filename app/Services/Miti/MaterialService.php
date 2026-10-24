<?php

declare(strict_types=1);

namespace App\Services\Miti;

use App\Models\MitiMaterial;
use App\Models\MitiMaterialCategory;
use App\Models\User;
use App\Services\Miti\Bunny\MaterialStorage;
use Illuminate\Database\Eloquent\Builder;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Downloadable materials as a partner sees them. Unlike videos, a material
 * category the partner's rank does not open is hidden (legacy rule), and
 * its files answer 404.
 */
final class MaterialService
{
    public function __construct(private readonly MitiAccess $access, private readonly MaterialStorage $storage) {}

    /** @return list<array<string, mixed>> */
    public function categories(User $user, string $language): array
    {
        return $this->visible($user)->where('language', $language)
            ->withCount(['materials' => fn (Builder $material) => $material->where('is_published', true)])
            ->orderBy('sort_order')->orderBy('id')->get()
            ->map(fn (MitiMaterialCategory $category): array => $this->presentCategory($category))->all();
    }

    /** @return array{category: array<string, mixed>, materials: list<array<string, mixed>>} */
    public function category(User $user, int $categoryId, string $language): array
    {
        $group = MitiMaterialCategory::query()->whereKey($categoryId)->value('translation_group') ?? throw new NotFoundHttpException;
        $category = $this->visible($user)->where('translation_group', $group)->where('language', $language)
            ->withCount(['materials' => fn (Builder $material) => $material->where('is_published', true)])->first()
            ?? throw new NotFoundHttpException;

        return [
            'category' => $this->presentCategory($category),
            'materials' => $category->materials()->where('is_published', true)->orderBy('sort_order')->orderBy('id')->get()
                ->map(fn (MitiMaterial $material): array => [
                    'id' => $material->id,
                    'title' => $material->title,
                    'description' => $material->description,
                    'original_filename' => $material->original_filename,
                    'file_extension' => $material->file_extension,
                    'mime_type' => $material->mime_type,
                    'file_size' => $material->file_size,
                ])->all(),
        ];
    }

    public function download(User $user, int $materialId): StreamedResponse
    {
        $material = MitiMaterial::query()->where('is_published', true)
            ->whereHas('category', fn (Builder $category) => $category->where('is_published', true)
                ->where('required_rank', '<=', $this->access->effectiveRank($user)))
            ->find($materialId) ?? throw new NotFoundHttpException(__('miti.materialUnavailable'));

        return $this->storage->download($material->disk, $material->storage_path, $material->original_filename, $material->mime_type, $material->file_size);
    }

    /** @return Builder<MitiMaterialCategory> */
    private function visible(User $user): Builder
    {
        return MitiMaterialCategory::query()->where('is_published', true)
            ->where('required_rank', '<=', $this->access->effectiveRank($user));
    }

    /** @return array<string, mixed> */
    private function presentCategory(MitiMaterialCategory $category): array
    {
        return [
            'id' => $category->id,
            'language' => $category->language,
            'title' => $category->title,
            'description' => $category->description,
            'required_rank' => $category->required_rank,
            'materials_count' => (int) $category->materials_count,
            'sort_order' => $category->sort_order,
        ];
    }
}
