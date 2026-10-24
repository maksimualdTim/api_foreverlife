<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Miti;

use App\Http\Controllers\Controller;
use App\Models\MitiMaterial;
use App\Services\Miti\Bunny\MaterialStorage;
use App\Services\Miti\MaterialAdminService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class MaterialController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['category_id' => ['sometimes', 'nullable', 'integer'], 'search' => ['sometimes', 'nullable', 'string', 'max:100'], 'page' => ['sometimes', 'integer', 'min:1']]);
        $materials = MitiMaterial::query()->with('category')
            ->when($data['category_id'] ?? null, fn (Builder $query, int $id) => $query->where('category_id', $id))
            ->when($data['search'] ?? null, fn (Builder $query, string $search) => $query->where('title', 'ilike', '%'.addcslashes($search, '%_\\').'%'))
            ->orderBy('category_id')->orderBy('sort_order')->orderBy('id')
            ->paginate(20)->withPath('/office/admin/miti/materials')->withQueryString();

        return response()->json(['materials' => $materials->through(fn (MitiMaterial $material): array => $this->present($material))]);
    }

    public function store(Request $request, MaterialAdminService $materials): JsonResponse
    {
        $data = $request->validate([
            'category_id' => ['required', 'integer', Rule::exists('miti_material_categories', 'id')],
            'title' => ['required', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'sort_order' => ['sometimes', 'integer', 'between:-100000,100000'],
            'is_published' => ['sometimes', 'boolean'],
            'file' => ['required', 'file', 'max:'.(int) config('miti.material_max_kb')],
        ]);

        return response()->json(['material' => $this->present($materials->create($data, $request->file('file'), $request->user())->load('category'))], 201);
    }

    public function update(Request $request, MitiMaterial $material, MaterialAdminService $materials): JsonResponse
    {
        $data = $request->validate([
            'category_id' => ['sometimes', 'integer', Rule::exists('miti_material_categories', 'id')],
            'title' => ['sometimes', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'sort_order' => ['sometimes', 'integer', 'between:-100000,100000'],
            'is_published' => ['sometimes', 'boolean'],
            'file' => ['sometimes', 'nullable', 'file', 'max:'.(int) config('miti.material_max_kb')],
        ]);

        return response()->json(['material' => $this->present($materials->update($material, $data, $request->file('file'), $request->user())->load('category'))]);
    }

    public function destroy(MitiMaterial $material, MaterialAdminService $materials): JsonResponse
    {
        $materials->delete($material);

        return response()->json(null, 204);
    }

    public function download(MitiMaterial $material, MaterialStorage $storage): StreamedResponse
    {
        return $storage->download($material->disk, $material->storage_path, $material->original_filename, $material->mime_type, $material->file_size);
    }

    /** @return array<string, mixed> */
    private function present(MitiMaterial $material): array
    {
        return [
            'id' => $material->id,
            'category_id' => $material->category_id,
            'category_title' => $material->category?->title,
            'language' => $material->category?->language,
            'title' => $material->title,
            'description' => $material->description,
            'original_filename' => $material->original_filename,
            'file_extension' => $material->file_extension,
            'mime_type' => $material->mime_type,
            'file_size' => $material->file_size,
            'disk' => $material->disk,
            'sort_order' => $material->sort_order,
            'is_published' => $material->is_published,
            'updated_at' => $material->updated_at?->toISOString(),
        ];
    }
}
