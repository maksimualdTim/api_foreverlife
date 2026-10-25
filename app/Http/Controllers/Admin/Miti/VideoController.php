<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Miti;

use App\Enums\MitiSection;
use App\Enums\MitiVideoStatus;
use App\Http\Controllers\Controller;
use App\Models\MitiVideo;
use App\Services\Miti\MitiAccess;
use App\Services\Miti\TranslationLinker;
use App\Services\Miti\VideoAdminService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Learning and media videos. Files go from the admin's browser straight to Bunny (TUS). */
final class VideoController extends Controller
{
    public function index(Request $request, string $section): JsonResponse
    {
        $data = $request->validate([
            'category_id' => ['sometimes', 'nullable', 'integer'],
            'language' => ['sometimes', 'nullable', Rule::in(MitiAccess::languages())],
            'status' => ['sometimes', 'nullable', Rule::enum(MitiVideoStatus::class)],
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $videos = MitiVideo::query()->with('category')
            ->whereHas('category', fn (Builder $category) => $category->where('section', $section)
                ->when($data['language'] ?? null, fn (Builder $query, string $language) => $query->where('language', $language)))
            ->when($data['category_id'] ?? null, fn (Builder $query, int $id) => $query->where('category_id', $id))
            ->when($data['status'] ?? null, fn (Builder $query, string $status) => $query->where('status', $status))
            ->when($data['search'] ?? null, fn (Builder $query, string $search) => $query->where('title', 'ilike', '%'.addcslashes($search, '%_\\').'%'))
            ->orderBy('category_id')->orderBy('sort_order')->orderBy('id')
            ->paginate(20)->withPath('/office/admin/miti/'.$section.'/videos')->withQueryString();

        return response()->json(['section' => $section, 'videos' => $videos->through(fn (MitiVideo $video): array => self::present($video))]);
    }

    public function show(string $section, int $video, TranslationLinker $translations): JsonResponse
    {
        $model = $this->find($section, $video);

        return response()->json(['video' => [...self::present($model), 'translations' => $translations->versions($model)]]);
    }

    public function uploadSession(Request $request, string $section, VideoAdminService $videos): JsonResponse
    {
        $data = $request->validate([
            'category_id' => ['required', 'integer', Rule::exists('miti_video_categories', 'id')->where('section', $section)],
            'title' => ['required', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'sort_order' => ['sometimes', 'integer', 'between:-100000,100000'],
            'is_published' => ['sometimes', 'boolean'],
            'translation_of' => ['sometimes', 'nullable', 'integer'],
        ]);
        $session = $videos->createUploadSession($data, $request->user());

        return response()->json(['video' => self::present($session['video']), 'upload' => $session['upload']], 201);
    }

    public function update(Request $request, string $section, int $video, VideoAdminService $videos): JsonResponse
    {
        $data = $request->validate([
            'category_id' => ['sometimes', 'integer', Rule::exists('miti_video_categories', 'id')->where('section', $section)],
            'title' => ['sometimes', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'sort_order' => ['sometimes', 'integer', 'between:-100000,100000'],
            'is_published' => ['sometimes', 'boolean'],
            'preview' => ['sometimes', 'nullable', 'image', 'mimes:jpeg,png,webp', 'max:10240'],
            'remove_preview' => ['sometimes', 'boolean'],
        ]);
        $model = $videos->updateVideo($this->find($section, $video), $data, $request->user(), $request->file('preview'), $request->boolean('remove_preview'));

        return response()->json(['video' => self::present($model)]);
    }

    public function sync(string $section, int $video, VideoAdminService $videos): JsonResponse
    {
        return response()->json(['video' => self::present($videos->sync($this->find($section, $video)))]);
    }

    public function destroy(string $section, int $video, VideoAdminService $videos): JsonResponse
    {
        $videos->deleteVideo($this->find($section, $video));

        return response()->json(null, 204);
    }

    public function link(Request $request, string $section, int $video, TranslationLinker $translations): JsonResponse
    {
        $data = $request->validate(['target_id' => ['required', 'integer']]);
        $model = $this->find($section, $video);
        $translations->link($model, $this->find($section, $data['target_id']));

        return response()->json(['translations' => $translations->versions($model->refresh())]);
    }

    public function unlink(string $section, int $video, TranslationLinker $translations): JsonResponse
    {
        $model = $this->find($section, $video);
        $translations->unlink($model);

        return response()->json(['translations' => $translations->versions($model->refresh())]);
    }

    private function find(string $section, int $id): MitiVideo
    {
        return MitiVideo::query()->with('category')->whereHas('category', fn (Builder $category) => $category->where('section', MitiSection::from($section)))->findOrFail($id);
    }

    /** @return array<string, mixed> */
    public static function present(MitiVideo $video): array
    {
        return [
            'id' => $video->id,
            'category_id' => $video->category_id,
            'category_title' => $video->category?->title,
            'section' => $video->category?->section->value,
            'language' => $video->category?->language,
            'translation_group' => $video->translation_group,
            'bunny_video_id' => $video->bunny_video_id,
            'title' => $video->title,
            'description' => $video->description,
            'duration_seconds' => $video->duration_seconds,
            'sort_order' => $video->sort_order,
            'status' => $video->status->value,
            'is_published' => $video->is_published,
            'thumbnail_url' => $video->thumbnail_url,
            'preview_url' => $video->coverUrl(),
            'has_custom_preview' => $video->preview_path !== null,
            'created_at' => $video->created_at?->toISOString(),
            'updated_at' => $video->updated_at?->toISOString(),
        ];
    }
}
