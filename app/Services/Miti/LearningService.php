<?php

declare(strict_types=1);

namespace App\Services\Miti;

use App\Enums\MitiSection;
use App\Enums\MitiVideoStatus;
use App\Models\MitiFirstStep;
use App\Models\MitiVideo;
use App\Models\MitiVideoCategory;
use App\Models\MitiVideoProgress;
use App\Models\User;
use App\Services\Miti\Bunny\BunnyStreamClient;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

/**
 * Lessons and the media gallery as a partner sees them. Locked categories
 * stay visible (with the rank that opens them); playback and progress are
 * refused for them. Any language version of a category or video may be
 * addressed: it is resolved to the version in the requested language.
 */
final class LearningService
{
    public function __construct(private readonly MitiAccess $access, private readonly BunnyStreamClient $stream) {}

    /** @return list<array<string, mixed>> */
    public function categories(User $user, MitiSection $section, string $language): array
    {
        $rank = $this->access->effectiveRank($user);

        return $this->withStatistics(MitiVideoCategory::query(), $user)
            ->where('section', $section)->where('language', $language)->where('is_published', true)
            ->orderBy('sort_order')->orderBy('id')->get()
            ->map(fn (MitiVideoCategory $category): array => $this->presentCategory($category, $rank))->all();
    }

    /** @return array{category: array<string, mixed>, videos: list<array<string, mixed>>} */
    public function category(User $user, MitiSection $section, int $categoryId, string $language): array
    {
        $category = $this->withStatistics($this->resolveCategoryQuery($section, $categoryId, $language), $user)->first()
            ?? throw new NotFoundHttpException;
        $rank = $this->access->effectiveRank($user);
        $canAccess = $rank >= $category->required_rank;

        $videos = $category->videos()->watchable()->ordered()->get();
        $progress = $this->progressFor($user, $videos->modelKeys());

        return [
            'category' => $this->presentCategory($category, $rank),
            'videos' => $videos->map(fn (MitiVideo $video): array => [
                ...$this->presentVideo($video, $progress->get($video->id)),
                'can_access' => $canAccess,
            ])->values()->all(),
        ];
    }

    /** @return array{video_id: int, category_id: int, title: string, description: ?string, player_url: string, expires_at: int, duration_seconds: int, watched_seconds: int, completed: bool} */
    public function playback(User $user, int $videoId, string $language, ?MitiSection $section = null): array
    {
        $video = $this->resolveVideo($videoId, $language, $section);
        abort_unless($this->access->allows($user, $video->category->required_rank), 403, __('miti.forbidden'));

        return $this->sign($user, $video);
    }

    /** First Steps are open to every partner (legacy rule): no rank check. */
    public function firstStepPlayback(User $user, int $stepId): array
    {
        $step = MitiFirstStep::query()->where('is_active', true)->findOrFail($stepId);
        $video = $step->video_id === null ? null : MitiVideo::query()->watchable()->with('category')->find($step->video_id);
        if ($video === null || ! $video->category->is_published) {
            throw new NotFoundHttpException(__('miti.videoUnavailable'));
        }

        return $this->sign($user, $video);
    }

    public function saveProgress(User $user, int $videoId, string $language, int $watchedSeconds, bool $completed): MitiVideoProgress
    {
        $video = $this->resolveVideo($videoId, $language);
        $isFirstStep = MitiFirstStep::query()->where('is_active', true)->where('video_id', $video->id)->exists();
        if (! $isFirstStep && ! $this->access->allows($user, $video->category->required_rank)) {
            throw new AccessDeniedHttpException(__('miti.forbidden'));
        }
        $watched = $video->duration_seconds > 0 ? min(max(0, $watchedSeconds), $video->duration_seconds) : max(0, $watchedSeconds);
        $this->upsertProgress($user->id, $video->id, $watched, $completed);

        return MitiVideoProgress::query()->where('user_id', $user->id)->where('video_id', $video->id)->sole();
    }

    /**
     * Progress only grows: seconds keep their maximum, completion sticks and
     * keeps its first date. Shared with the legacy importer.
     */
    public function upsertProgress(int $userId, int $videoId, int $watchedSeconds, bool $completed, ?CarbonImmutable $at = null, ?CarbonImmutable $completedAt = null, ?CarbonImmutable $playedAt = null): void
    {
        $at ??= CarbonImmutable::now();
        DB::statement(<<<'SQL'
            INSERT INTO miti_video_progress (user_id, video_id, watched_seconds, completed, completed_at, last_played_at, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ON CONFLICT (user_id, video_id) DO UPDATE SET
                watched_seconds = GREATEST(miti_video_progress.watched_seconds, EXCLUDED.watched_seconds),
                completed = miti_video_progress.completed OR EXCLUDED.completed,
                completed_at = COALESCE(miti_video_progress.completed_at, EXCLUDED.completed_at),
                last_played_at = GREATEST(miti_video_progress.last_played_at, EXCLUDED.last_played_at),
                updated_at = GREATEST(miti_video_progress.updated_at, EXCLUDED.updated_at)
            SQL, [$userId, $videoId, $watchedSeconds, $completed, $completed ? ($completedAt ?? $at) : null, $playedAt ?? $at, $at, $at]);
    }

    /**
     * Videos the partner started and did not finish, most recent first.
     *
     * @return list<array<string, mixed>>
     */
    public function continueWatching(User $user, string $language, int $limit = 6): array
    {
        $rank = $this->access->effectiveRank($user);
        $rows = MitiVideoProgress::query()->where('user_id', $user->id)->where('completed', false)->where('watched_seconds', '>', 0)
            ->whereHas('video', fn (Builder $video) => $video->watchable()->whereNull('deleted_at')
                ->whereHas('category', fn (Builder $category) => $category->where('language', $language)->where('is_published', true)->where('required_rank', '<=', $rank)))
            ->with('video.category')->orderByDesc('last_played_at')->orderByDesc('updated_at')->limit($limit)->get();

        return $rows->map(fn (MitiVideoProgress $progress): array => [
            ...$this->presentVideo($progress->video, $progress),
            'section' => $progress->video->category->section->value,
            'category_id' => $progress->video->category_id,
            'category_title' => $progress->video->category->title,
        ])->all();
    }

    /** @return array{items: list<array<string, mixed>>, total: int, completed: int, percent: int} */
    public function firstSteps(User $user, string $language): array
    {
        $steps = MitiFirstStep::query()->where('language', $language)->where('is_active', true)
            ->orderBy('sort_order')->orderBy('id')->get();
        $videos = MitiVideo::query()->watchable()->whereIn('id', $steps->pluck('video_id')->filter())
            ->whereHas('category', fn (Builder $category) => $category->where('is_published', true))->with('category')->get()->keyBy('id');
        $progress = $this->progressFor($user, $videos->modelKeys());

        $items = $steps->map(function (MitiFirstStep $step) use ($videos, $progress): array {
            $video = $videos->get($step->video_id);
            $record = $video === null ? null : $progress->get($video->id);

            return [
                'id' => $step->id,
                'title' => $step->title,
                'description' => $step->description,
                'sort_order' => $step->sort_order,
                'video' => $video === null ? null : [...$this->presentVideo($video, $record), 'section' => $video->category->section->value],
                'completed' => (bool) $record?->completed,
            ];
        })->values()->all();
        $completed = count(array_filter($items, fn (array $item): bool => $item['completed']));

        return ['items' => $items, 'total' => count($items), 'completed' => $completed, 'percent' => $items === [] ? 0 : intdiv($completed * 100, count($items))];
    }

    /** The version of a video in $language, through the translation groups of the video and its category. */
    public function resolveVideo(int $videoId, string $language, ?MitiSection $section = null): MitiVideo
    {
        $source = MitiVideo::query()->with('category')->find($videoId) ?? throw new NotFoundHttpException;
        if ($section !== null && $source->category->section !== $section) {
            throw new NotFoundHttpException;
        }

        return MitiVideo::query()->watchable()->with('category')
            ->where('translation_group', $source->translation_group)
            ->whereHas('category', fn (Builder $category) => $category->where('translation_group', $source->category->translation_group)
                ->where('section', $source->category->section)->where('language', $language)->where('is_published', true))
            ->first() ?? throw new NotFoundHttpException;
    }

    /** @return Builder<MitiVideoCategory> */
    private function resolveCategoryQuery(MitiSection $section, int $categoryId, string $language): Builder
    {
        $group = MitiVideoCategory::query()->where('section', $section)->whereKey($categoryId)->value('translation_group')
            ?? throw new NotFoundHttpException;

        return MitiVideoCategory::query()->where('translation_group', $group)->where('section', $section)
            ->where('language', $language)->where('is_published', true);
    }

    /**
     * @param  Builder<MitiVideoCategory>  $query
     * @return Builder<MitiVideoCategory>
     */
    private function withStatistics(Builder $query, User $user): Builder
    {
        $watchable = fn (Builder $video) => $video->watchable();

        return $query->select('miti_video_categories.*')
            ->withCount(['videos as videos_count' => $watchable])
            ->withSum(['videos as total_duration_seconds' => $watchable], 'duration_seconds')
            ->selectSub(fn ($sub) => $sub->from('miti_video_progress as p')->join('miti_videos as v', 'v.id', '=', 'p.video_id')
                ->whereColumn('v.category_id', 'miti_video_categories.id')->where('p.user_id', $user->id)
                ->where('v.is_published', true)->where('v.status', MitiVideoStatus::Ready->value)->whereNull('v.deleted_at')
                ->selectRaw('COUNT(*) FILTER (WHERE p.completed)'), 'completed_videos_count')
            ->selectSub(fn ($sub) => $sub->from('miti_video_progress as p')->join('miti_videos as v', 'v.id', '=', 'p.video_id')
                ->whereColumn('v.category_id', 'miti_video_categories.id')->where('p.user_id', $user->id)
                ->where('v.is_published', true)->where('v.status', MitiVideoStatus::Ready->value)->whereNull('v.deleted_at')
                ->selectRaw('COALESCE(SUM(LEAST(p.watched_seconds, v.duration_seconds)), 0)'), 'watched_seconds');
    }

    /** @return array<string, mixed> */
    private function presentCategory(MitiVideoCategory $category, int $rank): array
    {
        $videos = (int) $category->videos_count;
        $completed = (int) $category->completed_videos_count;

        return [
            'id' => $category->id,
            'section' => $category->section->value,
            'language' => $category->language,
            'title' => $category->title,
            'description' => $category->description,
            'preview_url' => $category->previewUrl(),
            'required_rank' => $category->required_rank,
            'required_rank_code' => MitiAccess::rankCode($category->required_rank),
            'current_rank' => $rank,
            'current_rank_code' => MitiAccess::rankCode($rank),
            'can_access' => $rank >= $category->required_rank,
            'videos_count' => $videos,
            'total_duration_seconds' => (int) $category->total_duration_seconds,
            'completed_videos_count' => $completed,
            'watched_seconds' => (int) $category->watched_seconds,
            'progress_percent' => $videos === 0 ? 0 : (int) round($completed * 100 / $videos),
            'sort_order' => $category->sort_order,
        ];
    }

    /** @return array<string, mixed> */
    private function presentVideo(MitiVideo $video, ?MitiVideoProgress $progress): array
    {
        return [
            'id' => $video->id,
            'title' => $video->title,
            'description' => $video->description,
            'duration_seconds' => $video->duration_seconds,
            'sort_order' => $video->sort_order,
            'thumbnail_url' => $video->coverUrl(),
            'progress' => $progress === null ? null : [
                'watched_seconds' => $progress->watched_seconds,
                'completed' => $progress->completed,
                'completed_at' => $progress->completed_at?->toISOString(),
                'percent' => $progress->percent($video->duration_seconds),
            ],
        ];
    }

    /**
     * @param  list<int>  $videoIds
     * @return Collection<int, MitiVideoProgress>
     */
    private function progressFor(User $user, array $videoIds): Collection
    {
        return $videoIds === [] ? new Collection : MitiVideoProgress::query()->where('user_id', $user->id)
            ->whereIn('video_id', $videoIds)->get()->keyBy('video_id');
    }

    /** @return array{video_id: int, category_id: int, title: string, description: ?string, player_url: string, expires_at: int, duration_seconds: int, watched_seconds: int, completed: bool} */
    private function sign(User $user, MitiVideo $video): array
    {
        $expiresAt = CarbonImmutable::now()->addMinutes(max(1, (int) config('miti.playback_ttl_minutes')));
        try {
            $url = $this->stream->signedEmbedUrl($video->bunny_video_id, $expiresAt);
        } catch (RuntimeException $exception) {
            Log::error('MITI playback cannot be signed', ['video_id' => $video->id, 'error' => $exception->getMessage()]);

            throw new ServiceUnavailableHttpException(null, __('miti.videoUnavailable'));
        }
        $progress = MitiVideoProgress::query()->where('user_id', $user->id)->where('video_id', $video->id)->first();
        if ($progress !== null) {
            $progress->forceFill(['last_played_at' => now()])->saveQuietly();
        }

        return [
            'video_id' => $video->id,
            'category_id' => $video->category_id,
            'title' => $video->title,
            'description' => $video->description,
            'player_url' => $url,
            'expires_at' => $expiresAt->getTimestamp(),
            'duration_seconds' => $video->duration_seconds,
            'watched_seconds' => $progress?->watched_seconds ?? 0,
            'completed' => (bool) $progress?->completed,
        ];
    }
}
