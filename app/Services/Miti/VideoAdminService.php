<?php

declare(strict_types=1);

namespace App\Services\Miti;

use App\Enums\MitiVideoStatus;
use App\Models\MitiVideo;
use App\Models\MitiVideoCategory;
use App\Models\User;
use App\Services\Miti\Bunny\BunnyStreamClient;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Categories and videos on the Bunny Stream side. A category's Bunny
 * collection is created with its first upload, so categories can be
 * prepared without Bunny; the browser uploads the file straight to Bunny.
 */
final class VideoAdminService
{
    public function __construct(
        private readonly BunnyStreamClient $stream,
        private readonly TranslationLinker $translations,
        private readonly MitiPreviews $previews,
    ) {}

    /** @param array<string, mixed> $data */
    public function saveCategory(MitiVideoCategory $category, array $data, User $admin, ?UploadedFile $preview, bool $removePreview): MitiVideoCategory
    {
        $titleChanged = $category->exists && isset($data['title']) && $data['title'] !== $category->title;
        $category->fill(collect($data)->only(['section', 'language', 'title', 'description', 'required_rank', 'sort_order', 'is_published'])->all());
        $category->preview_path = $this->previews->replace($category->preview_path, $preview, $removePreview, 'categories');
        $category->updated_by = $admin->id;
        $category->created_by ??= $admin->id;

        $this->assertLanguageFree($category);
        $category->save();

        if ($titleChanged && $category->bunny_collection_id !== null) {
            $this->stream->updateCollection($category->bunny_collection_id, $this->collectionName($category));
        }

        return $category;
    }

    public function deleteCategory(MitiVideoCategory $category): void
    {
        if ($category->videos()->exists()) {
            throw ValidationException::withMessages(['category' => __('miti.categoryNotEmpty')]);
        }
        if ($category->bunny_collection_id !== null) {
            $this->stream->deleteCollection($category->bunny_collection_id);
        }
        DB::transaction(function () use ($category): void {
            // Deleted videos keep their rows (and the progress history) until their category goes.
            $category->videos()->onlyTrashed()->forceDelete();
            $category->delete();
        });
        $this->previews->delete($category->preview_path);
    }

    /**
     * @param  array{category_id: int, title: string, description?: ?string, sort_order?: int, is_published?: bool, translation_of?: ?int}  $data
     * @return array{video: MitiVideo, upload: array<string, mixed>}
     */
    public function createUploadSession(array $data, User $admin): array
    {
        $category = MitiVideoCategory::query()->findOrFail($data['category_id']);
        $group = null;
        if (($data['translation_of'] ?? null) !== null) {
            $source = MitiVideo::query()->with('category')->findOrFail($data['translation_of']);
            if ($source->category->translation_group !== $category->translation_group) {
                throw ValidationException::withMessages(['translation_of' => __('miti.translationCategory')]);
            }
            if ($source->category->language === $category->language
                || MitiVideo::query()->where('translation_group', $source->translation_group)->whereHas('category', fn ($query) => $query->where('language', $category->language))->exists()) {
                throw ValidationException::withMessages(['translation_of' => __('miti.translationExists')]);
            }
            $group = $source->translation_group;
        }

        if ($category->bunny_collection_id === null) {
            $category->forceFill(['bunny_collection_id' => $this->stream->createCollection($this->collectionName($category))])->save();
        }
        $guid = $this->stream->createVideo($data['title'], $category->bunny_collection_id);

        try {
            $video = MitiVideo::query()->create([
                'category_id' => $category->id,
                'translation_group' => $group,
                'bunny_video_id' => $guid,
                'title' => $data['title'],
                'description' => $data['description'] ?? null,
                'sort_order' => $data['sort_order'] ?? 0,
                'status' => MitiVideoStatus::Created,
                'is_published' => $data['is_published'] ?? false,
                'created_by' => $admin->id,
                'updated_by' => $admin->id,
            ]);
        } catch (Throwable $exception) {
            $this->deleteRemoteQuietly($guid);

            throw $exception;
        }

        $expiresAt = CarbonImmutable::now()->addHours(max(1, (int) config('miti.upload_ttl_hours')));

        return ['video' => $video->load('category'), 'upload' => $this->stream->uploadCredentials($guid, $expiresAt)];
    }

    /** @param array<string, mixed> $data */
    public function updateVideo(MitiVideo $video, array $data, User $admin, ?UploadedFile $preview, bool $removePreview): MitiVideo
    {
        $category = isset($data['category_id']) ? MitiVideoCategory::query()->findOrFail($data['category_id']) : $video->category;
        if (! $category->is($video->category)) {
            if ($category->section !== $video->category->section) {
                throw ValidationException::withMessages(['category_id' => __('miti.translationSection')]);
            }
            if ($category->translation_group !== $video->category->translation_group
                && MitiVideo::query()->where('translation_group', $video->translation_group)->whereKeyNot($video->id)->exists()) {
                throw ValidationException::withMessages(['category_id' => __('miti.unlinkFirst')]);
            }
        }
        $title = $data['title'] ?? $video->title;
        if ($title !== $video->title || ! $category->is($video->category)) {
            if ($category->bunny_collection_id === null) {
                $category->forceFill(['bunny_collection_id' => $this->stream->createCollection($this->collectionName($category))])->save();
            }
            $this->stream->updateVideo($video->bunny_video_id, $title, $category->bunny_collection_id);
        }

        $video->fill([
            ...collect($data)->only(['title', 'description', 'sort_order', 'is_published'])->all(),
            'category_id' => $category->id,
            'updated_by' => $admin->id,
        ]);
        $video->preview_path = $this->previews->replace($video->preview_path, $preview, $removePreview, 'videos');
        $video->save();

        return $video->load('category');
    }

    public function deleteVideo(MitiVideo $video): void
    {
        $this->stream->deleteVideo($video->bunny_video_id);
        $video->delete();
        DB::table('miti_first_steps')->where('video_id', $video->id)->update(['video_id' => null, 'updated_at' => now()]);
    }

    public function sync(MitiVideo $video): MitiVideo
    {
        $remote = $this->stream->video($video->bunny_video_id);
        $video->forceFill([
            'status' => $remote['status'],
            'duration_seconds' => $remote['duration_seconds'],
            'thumbnail_url' => $remote['thumbnail_url'] ?? $video->thumbnail_url,
        ])->save();

        return $video;
    }

    /** Fallback for missed webhooks: refreshes every video still encoding. */
    public function syncPending(): int
    {
        $synced = 0;
        MitiVideo::query()->whereIn('status', [MitiVideoStatus::Created, MitiVideoStatus::Uploading, MitiVideoStatus::Processing])
            ->where('created_at', '>', now()->subDays(7))->orderBy('id')->each(function (MitiVideo $video) use (&$synced): void {
                try {
                    $this->sync($video);
                    $synced++;
                } catch (RuntimeException $exception) {
                    Log::warning('MITI video sync failed', ['video_id' => $video->id, 'error' => $exception->getMessage()]);
                }
            });

        return $synced;
    }

    public function translations(): TranslationLinker
    {
        return $this->translations;
    }

    private function assertLanguageFree(MitiVideoCategory $category): void
    {
        $taken = MitiVideoCategory::query()->where('translation_group', $category->translation_group)
            ->where('language', $category->language)->when($category->exists, fn ($query) => $query->whereKeyNot($category->id))->exists();
        if ($category->translation_group !== null && $taken) {
            throw ValidationException::withMessages(['language' => __('miti.translationExists')]);
        }
    }

    private function collectionName(MitiVideoCategory $category): string
    {
        return sprintf('[%s] [%s] %s', $category->section->value, strtoupper($category->language), $category->title);
    }

    private function deleteRemoteQuietly(string $guid): void
    {
        try {
            $this->stream->deleteVideo($guid);
        } catch (RuntimeException $exception) {
            Log::warning('Orphan Bunny video left behind', ['guid' => $guid, 'error' => $exception->getMessage()]);
        }
    }
}
