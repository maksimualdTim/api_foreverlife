<?php

declare(strict_types=1);

namespace App\Services\Miti;

use App\Models\MitiMaterial;
use App\Models\MitiMaterialCategory;
use App\Models\User;
use App\Services\Miti\Bunny\MaterialStorage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/** Material categories and files; new files go to the disk in MITI_MATERIALS_DISK. */
final class MaterialAdminService
{
    public function __construct(private readonly MaterialStorage $storage) {}

    /** @param array<string, mixed> $data */
    public function saveCategory(MitiMaterialCategory $category, array $data, User $admin): MitiMaterialCategory
    {
        $category->fill(collect($data)->only(['language', 'title', 'description', 'required_rank', 'sort_order', 'is_published'])->all());
        $category->updated_by = $admin->id;
        $category->created_by ??= $admin->id;
        if ($category->translation_group !== null && MitiMaterialCategory::query()->where('translation_group', $category->translation_group)
            ->where('language', $category->language)->when($category->exists, fn ($query) => $query->whereKeyNot($category->id))->exists()) {
            throw ValidationException::withMessages(['language' => __('miti.translationExists')]);
        }
        $category->save();

        return $category;
    }

    public function deleteCategory(MitiMaterialCategory $category): void
    {
        if ($category->materials()->exists()) {
            throw ValidationException::withMessages(['category' => __('miti.categoryNotEmpty')]);
        }
        $category->delete();
    }

    /** @param array<string, mixed> $data */
    public function create(array $data, UploadedFile $file, User $admin): MitiMaterial
    {
        $category = MitiMaterialCategory::query()->findOrFail($data['category_id']);
        [$disk, $path] = $this->store($category, $file);

        try {
            return MitiMaterial::query()->create([
                ...collect($data)->only(['category_id', 'title', 'description', 'sort_order', 'is_published'])->all(),
                ...$this->fileAttributes($file, $disk, $path),
                'created_by' => $admin->id,
                'updated_by' => $admin->id,
            ]);
        } catch (Throwable $exception) {
            $this->deleteQuietly($disk, $path);

            throw $exception;
        }
    }

    /** @param array<string, mixed> $data */
    public function update(MitiMaterial $material, array $data, ?UploadedFile $file, User $admin): MitiMaterial
    {
        $previous = null;
        if ($file !== null) {
            $category = MitiMaterialCategory::query()->findOrFail($data['category_id'] ?? $material->category_id);
            [$disk, $path] = $this->store($category, $file);
            $previous = [$material->disk, $material->storage_path];
            $material->fill($this->fileAttributes($file, $disk, $path));
        }
        $material->fill([...collect($data)->only(['category_id', 'title', 'description', 'sort_order', 'is_published'])->all(), 'updated_by' => $admin->id]);
        $material->save();
        if ($previous !== null) {
            $this->deleteQuietly(...$previous);
        }

        return $material;
    }

    public function delete(MitiMaterial $material): void
    {
        $this->storage->delete($material->disk, $material->storage_path);
        $material->delete();
    }

    /** @return array{0: string, 1: string} */
    private function store(MitiMaterialCategory $category, UploadedFile $file): array
    {
        $disk = (string) config('miti.materials_disk');
        $extension = strtolower($file->getClientOriginalExtension() ?: ($file->guessExtension() ?? 'bin'));
        $path = sprintf('%s/materials/%s.%s', $category->language, Str::uuid(), preg_replace('/[^a-z0-9]/', '', $extension) ?: 'bin');
        $this->storage->put($disk, $path, $file);

        return [$disk, $path];
    }

    /** @return array<string, mixed> */
    private function fileAttributes(UploadedFile $file, string $disk, string $path): array
    {
        return [
            'original_filename' => Str::limit(basename($file->getClientOriginalName()), 250, ''),
            'disk' => $disk,
            'storage_path' => $path,
            'file_extension' => pathinfo($path, PATHINFO_EXTENSION),
            'mime_type' => $file->getMimeType() ?? 'application/octet-stream',
            'file_size' => (int) $file->getSize(),
        ];
    }

    private function deleteQuietly(string $disk, string $path): void
    {
        try {
            $this->storage->delete($disk, $path);
        } catch (RuntimeException $exception) {
            Log::warning('MITI material file left behind', ['disk' => $disk, 'path' => $path, 'error' => $exception->getMessage()]);
        }
    }
}
