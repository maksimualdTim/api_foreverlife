<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Miti;

use App\Http\Controllers\Controller;
use App\Models\MitiMaterialCategory;
use App\Services\Miti\MaterialAdminService;
use App\Services\Miti\MitiAccess;
use App\Services\Miti\TranslationLinker;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class MaterialCategoryController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['language' => ['sometimes', 'nullable', Rule::in(MitiAccess::languages())]]);
        $categories = MitiMaterialCategory::query()->when($data['language'] ?? null, fn (Builder $query, string $language) => $query->where('language', $language))
            ->withCount('materials')->orderBy('sort_order')->orderBy('id')->get();
        $groups = MitiMaterialCategory::query()->whereIn('translation_group', $categories->pluck('translation_group'))->get(['id', 'translation_group', 'language', 'title'])->groupBy('translation_group');

        return response()->json([
            'languages' => MitiAccess::languages(),
            'categories' => $categories->map(fn (MitiMaterialCategory $category): array => [
                ...self::present($category),
                'materials_count' => $category->materials_count,
                'translations' => $groups->get($category->translation_group, collect())->map(fn (MitiMaterialCategory $member): array => ['id' => $member->id, 'language' => $member->language, 'title' => $member->title])->sortBy('language')->values(),
            ])->all(),
        ]);
    }

    public function show(MitiMaterialCategory $category, TranslationLinker $translations): JsonResponse
    {
        return response()->json(['category' => [...self::present($category), 'translations' => $translations->versions($category)]]);
    }

    public function store(Request $request, MaterialAdminService $materials): JsonResponse
    {
        return response()->json(['category' => self::present($materials->saveCategory(new MitiMaterialCategory, $this->validated($request, true), $request->user()))], 201);
    }

    public function update(Request $request, MitiMaterialCategory $category, MaterialAdminService $materials): JsonResponse
    {
        return response()->json(['category' => self::present($materials->saveCategory($category, $this->validated($request, false), $request->user()))]);
    }

    public function destroy(MitiMaterialCategory $category, MaterialAdminService $materials): JsonResponse
    {
        $materials->deleteCategory($category);

        return response()->json(null, 204);
    }

    public function link(Request $request, MitiMaterialCategory $category, TranslationLinker $translations): JsonResponse
    {
        $data = $request->validate(['target_id' => ['required', 'integer']]);
        $translations->link($category, MitiMaterialCategory::query()->findOrFail($data['target_id']));

        return response()->json(['translations' => $translations->versions($category->refresh())]);
    }

    public function unlink(MitiMaterialCategory $category, TranslationLinker $translations): JsonResponse
    {
        $translations->unlink($category);

        return response()->json(['translations' => $translations->versions($category->refresh())]);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return $request->validate([
            'language' => [$required, Rule::in(MitiAccess::languages())],
            'title' => [$required, 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'required_rank' => ['sometimes', 'integer', 'between:-1,9'],
            'sort_order' => ['sometimes', 'integer', 'between:-100000,100000'],
            'is_published' => ['sometimes', 'boolean'],
        ]);
    }

    /** @return array<string, mixed> */
    public static function present(MitiMaterialCategory $category): array
    {
        return [
            'id' => $category->id,
            'language' => $category->language,
            'translation_group' => $category->translation_group,
            'title' => $category->title,
            'description' => $category->description,
            'required_rank' => $category->required_rank,
            'required_rank_code' => MitiAccess::rankCode($category->required_rank),
            'sort_order' => $category->sort_order,
            'is_published' => $category->is_published,
        ];
    }
}
