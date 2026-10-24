<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Miti;

use App\Http\Controllers\Controller;
use App\Models\MitiFirstStep;
use App\Models\MitiVideo;
use App\Services\Miti\MitiAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** The onboarding playlist; any watchable lesson or media video can be a step. */
final class FirstStepController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['language' => ['sometimes', 'nullable', Rule::in(MitiAccess::languages())]]);

        return response()->json([
            'languages' => MitiAccess::languages(),
            'steps' => MitiFirstStep::query()->with('video.category')
                ->when($data['language'] ?? null, fn (Builder $query, string $language) => $query->where('language', $language))
                ->orderBy('language')->orderBy('sort_order')->orderBy('id')->get()
                ->map(fn (MitiFirstStep $step): array => $this->present($step))->all(),
        ]);
    }

    public function videoOptions(Request $request): JsonResponse
    {
        $data = $request->validate(['language' => ['required', Rule::in(MitiAccess::languages())]]);

        return response()->json(['videos' => MitiVideo::query()->watchable()->with('category')
            ->whereHas('category', fn (Builder $category) => $category->where('language', $data['language'])->where('is_published', true))
            ->orderBy('category_id')->orderBy('sort_order')->orderBy('id')->get()
            ->map(fn (MitiVideo $video): array => [
                'id' => $video->id,
                'title' => $video->title,
                'category_title' => $video->category->title,
                'section' => $video->category->section->value,
                'duration_seconds' => $video->duration_seconds,
                'thumbnail_url' => $video->coverUrl(),
            ])->all()]);
    }

    public function store(Request $request): JsonResponse
    {
        $step = MitiFirstStep::query()->create($this->validated($request, true));

        return response()->json(['step' => $this->present($step->load('video.category'))], 201);
    }

    public function update(Request $request, MitiFirstStep $step): JsonResponse
    {
        $step->update($this->validated($request, false, $step));

        return response()->json(['step' => $this->present($step->load('video.category'))]);
    }

    public function destroy(MitiFirstStep $step): JsonResponse
    {
        $step->delete();

        return response()->json(null, 204);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, bool $creating, ?MitiFirstStep $step = null): array
    {
        $required = $creating ? 'required' : 'sometimes';
        $data = $request->validate([
            'language' => [$required, Rule::in(MitiAccess::languages())],
            'video_id' => [$required, 'integer'],
            'title' => [$required, 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'sort_order' => ['sometimes', 'integer', 'between:0,100000'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
        $language = $data['language'] ?? $step?->language;
        if (isset($data['video_id']) && ! MitiVideo::query()->watchable()->whereKey($data['video_id'])
            ->whereHas('category', fn (Builder $category) => $category->where('language', $language))->exists()) {
            throw ValidationException::withMessages(['video_id' => __('miti.firstStepVideo')]);
        }

        return $data;
    }

    /** @return array<string, mixed> */
    private function present(MitiFirstStep $step): array
    {
        return [
            'id' => $step->id,
            'language' => $step->language,
            'video_id' => $step->video_id,
            'video' => $step->video === null ? null : [
                'id' => $step->video->id,
                'title' => $step->video->title,
                'category_title' => $step->video->category?->title,
                'thumbnail_url' => $step->video->coverUrl(),
                'duration_seconds' => $step->video->duration_seconds,
                'is_watchable' => $step->video->is_published && $step->video->status->value === 'ready',
            ],
            'title' => $step->title,
            'description' => $step->description,
            'sort_order' => $step->sort_order,
            'is_active' => $step->is_active,
        ];
    }
}
