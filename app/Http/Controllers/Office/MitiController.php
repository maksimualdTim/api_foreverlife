<?php

declare(strict_types=1);

namespace App\Http\Controllers\Office;

use App\Enums\MitiSection;
use App\Http\Controllers\Controller;
use App\Models\MitiEvent;
use App\Models\MitiNews;
use App\Services\Miti\LearningService;
use App\Services\Miti\MaterialService;
use App\Services\Miti\MitiAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The MITI learning module in the partner cabinet. Every read takes the
 * content language in `lang` (default: the request language); access is
 * decided here, never by the client.
 */
final class MitiController extends Controller
{
    public function overview(Request $request, LearningService $learning, MitiAccess $access): JsonResponse
    {
        $language = $this->language($request);
        $user = $request->user();
        $rank = $access->effectiveRank($user);

        return response()->json([
            'language' => $language,
            'languages' => MitiAccess::languages(),
            'rank' => $rank,
            'rank_code' => MitiAccess::rankCode($rank),
            'first_steps' => collect($learning->firstSteps($user, $language))->except('items')->all(),
            'continue_watching' => $learning->continueWatching($user, $language),
            'events' => MitiEvent::query()->where('language', $language)->where('is_active', true)->where('starts_at', '>=', now())
                ->orderBy('starts_at')->limit(3)->get()->map(fn (MitiEvent $event): array => $this->presentEvent($event))->all(),
            'news' => MitiNews::query()->where('language', $language)->where('is_active', true)->latest()->latest('id')->limit(3)->get()
                ->map(fn (MitiNews $news): array => $this->presentNews($news, false))->all(),
        ]);
    }

    public function categories(Request $request, string $section, LearningService $learning): JsonResponse
    {
        $language = $this->language($request);

        return response()->json(['language' => $language, 'categories' => $learning->categories($request->user(), MitiSection::from($section), $language)]);
    }

    public function category(Request $request, string $section, int $category, LearningService $learning): JsonResponse
    {
        $language = $this->language($request);

        return response()->json(['language' => $language, ...$learning->category($request->user(), MitiSection::from($section), $category, $language)]);
    }

    public function playback(Request $request, int $video, LearningService $learning): JsonResponse
    {
        return response()->json(['playback' => $learning->playback($request->user(), $video, $this->language($request))]);
    }

    public function progress(Request $request, int $video, LearningService $learning): JsonResponse
    {
        $data = $request->validate([
            'watched_seconds' => ['required', 'integer', 'min:0', 'max:86400'],
            'completed' => ['required', 'boolean'],
        ]);
        $progress = $learning->saveProgress($request->user(), $video, $this->language($request), $data['watched_seconds'], $data['completed']);

        return response()->json(['progress' => [
            'video_id' => $progress->video_id,
            'watched_seconds' => $progress->watched_seconds,
            'completed' => $progress->completed,
            'completed_at' => $progress->completed_at?->toISOString(),
        ]]);
    }

    public function firstSteps(Request $request, LearningService $learning): JsonResponse
    {
        $language = $this->language($request);

        return response()->json(['language' => $language, ...$learning->firstSteps($request->user(), $language)]);
    }

    public function firstStepPlayback(Request $request, int $step, LearningService $learning): JsonResponse
    {
        return response()->json(['playback' => $learning->firstStepPlayback($request->user(), $step)]);
    }

    public function materialCategories(Request $request, MaterialService $materials): JsonResponse
    {
        $language = $this->language($request);

        return response()->json(['language' => $language, 'categories' => $materials->categories($request->user(), $language)]);
    }

    public function materialCategory(Request $request, int $category, MaterialService $materials): JsonResponse
    {
        $language = $this->language($request);

        return response()->json(['language' => $language, ...$materials->category($request->user(), $category, $language)]);
    }

    public function download(Request $request, int $material, MaterialService $materials): StreamedResponse
    {
        return $materials->download($request->user(), $material);
    }

    public function news(Request $request): JsonResponse
    {
        $language = $this->language($request);
        $page = MitiNews::query()->where('language', $language)->where('is_active', true)->latest()->latest('id')
            ->paginate($this->perPage($request))->withPath('/office/miti/news')->withQueryString();

        return response()->json(['language' => $language, 'news' => $page->through(fn (MitiNews $news): array => $this->presentNews($news, false))]);
    }

    public function newsItem(int $news): JsonResponse
    {
        $item = MitiNews::query()->where('is_active', true)->findOrFail($news);

        return response()->json(['news' => $this->presentNews($item, true)]);
    }

    public function events(Request $request): JsonResponse
    {
        $language = $this->language($request);
        $page = MitiEvent::query()->where('language', $language)->where('is_active', true)->where('starts_at', '>=', now()->subHours(3))
            ->orderBy('starts_at')->orderBy('id')->paginate($this->perPage($request))->withPath('/office/miti/events')->withQueryString();

        return response()->json(['language' => $language, 'events' => $page->through(fn (MitiEvent $event): array => $this->presentEvent($event))]);
    }

    private function language(Request $request): string
    {
        $data = $request->validate(['lang' => ['sometimes', 'nullable', 'string', Rule::in(MitiAccess::languages())]]);

        return MitiAccess::language($data['lang'] ?? null);
    }

    private function perPage(Request $request): int
    {
        $data = $request->validate(['per_page' => ['sometimes', 'integer', 'min:1', 'max:50'], 'page' => ['sometimes', 'integer', 'min:1']]);

        return (int) ($data['per_page'] ?? 12);
    }

    /** @return array<string, mixed> */
    private function presentNews(MitiNews $news, bool $withContent): array
    {
        return [
            'id' => $news->id,
            'language' => $news->language,
            'title' => $news->title,
            'preview_url' => $news->previewUrl(),
            'excerpt' => mb_strimwidth(trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($news->content)))), 0, 220, '…'),
            ...($withContent ? ['content' => $news->content] : []),
            'published_at' => $news->created_at?->toISOString(),
        ];
    }

    /** @return array<string, mixed> */
    private function presentEvent(MitiEvent $event): array
    {
        return [
            'id' => $event->id,
            'language' => $event->language,
            'title' => $event->title,
            'event_type' => $event->event_type->value,
            'starts_at' => $event->starts_at->toISOString(),
            'join_url' => $event->join_url,
        ];
    }
}
