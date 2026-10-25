<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Miti;

use App\Enums\MitiSection;
use App\Http\Controllers\Controller;
use App\Models\MitiVideoCategory;
use App\Services\Miti\MitiAccess;
use App\Services\Miti\TranslationLinker;
use App\Services\Miti\VideoAdminService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Lesson sections and media categories ({section} = learning | media). */
final class VideoCategoryController extends Controller
{
    public function index(Request $request, string $section): JsonResponse
    {
        $data = $request->validate(['language' => ['sometimes', 'nullable', Rule::in(MitiAccess::languages())], 'search' => ['sometimes', 'nullable', 'string', 'max:100']]);
        $categories = MitiVideoCategory::query()->where('section', $section)
            ->when($data['language'] ?? null, fn (Builder $query, string $language) => $query->where('language', $language))
            ->when($data['search'] ?? null, fn (Builder $query, string $search) => $query->where('title', 'ilike', '%'.addcslashes($search, '%_\\').'%'))
            ->withCount(['videos', 'videos as ready_videos_count' => fn (Builder $video) => $video->watchable()])
            ->withSum('videos as total_duration_seconds', 'duration_seconds')
            ->orderBy('sort_order')->orderBy('id')->get();
        $groups = MitiVideoCategory::query()->whereIn('translation_group', $categories->pluck('translation_group'))->get(['id', 'translation_group', 'language', 'title'])->groupBy('translation_group');

        return response()->json([
            'section' => $section,
            'languages' => MitiAccess::languages(),
            'categories' => $categories->map(fn (MitiVideoCategory $category): array => [
                ...$this->present($category),
                'videos_count' => $category->videos_count,
                'ready_videos_count' => $category->ready_videos_count,
                'total_duration_seconds' => (int) $category->total_duration_seconds,
                'translations' => $groups->get($category->translation_group, collect())->map(fn (MitiVideoCategory $member): array => ['id' => $member->id, 'language' => $member->language, 'title' => $member->title])->sortBy('language')->values(),
            ])->all(),
        ]);
    }

    public function show(string $section, int $category, TranslationLinker $translations): JsonResponse
    {
        $model = $this->find($section, $category);

        return response()->json(['category' => [...$this->present($model), 'translations' => $translations->versions($model)]]);
    }

    public function store(Request $request, string $section, VideoAdminService $videos): JsonResponse
    {
        $category = $videos->saveCategory(new MitiVideoCategory(['section' => $section]), $this->validated($request, true), $request->user(), $request->file('preview'), false);

        return response()->json(['category' => $this->present($category)], 201);
    }

    public function update(Request $request, string $section, int $category, VideoAdminService $videos): JsonResponse
    {
        $model = $this->find($section, $category);
        $model = $videos->saveCategory($model, $this->validated($request, false), $request->user(), $request->file('preview'), $request->boolean('remove_preview'));

        return response()->json(['category' => $this->present($model)]);
    }

    public function destroy(string $section, int $category, VideoAdminService $videos): JsonResponse
    {
        $videos->deleteCategory($this->find($section, $category));

        return response()->json(null, 204);
    }

    public function link(Request $request, string $section, int $category, TranslationLinker $translations): JsonResponse
    {
        $data = $request->validate(['target_id' => ['required', 'integer']]);
        $model = $this->find($section, $category);
        $translations->link($model, $this->find($section, $data['target_id']));

        return response()->json(['translations' => $translations->versions($model->refresh())]);
    }

    public function unlink(string $section, int $category, TranslationLinker $translations): JsonResponse
    {
        $model = $this->find($section, $category);
        $translations->unlink($model);

        return response()->json(['translations' => $translations->versions($model->refresh())]);
    }

    private function find(string $section, int $id): MitiVideoCategory
    {
        return MitiVideoCategory::query()->where('section', MitiSection::from($section))->findOrFail($id);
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
            'preview' => ['sometimes', 'nullable', 'image', 'mimes:jpeg,png,webp', 'max:10240'],
            'remove_preview' => ['sometimes', 'boolean'],
        ]);
    }

    /** @return array<string, mixed> */
    public static function present(MitiVideoCategory $category): array
    {
        return [
            'id' => $category->id,
            'section' => $category->section->value,
            'language' => $category->language,
            'translation_group' => $category->translation_group,
            'title' => $category->title,
            'description' => $category->description,
            'preview_url' => $category->previewUrl(),
            'required_rank' => $category->required_rank,
            'required_rank_code' => MitiAccess::rankCode($category->required_rank),
            'sort_order' => $category->sort_order,
            'is_published' => $category->is_published,
            'bunny_collection_id' => $category->bunny_collection_id,
            'updated_at' => $category->updated_at?->toISOString(),
        ];
    }
}
