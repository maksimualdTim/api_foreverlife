<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\MitiSection;
use App\Enums\MitiVideoStatus;
use App\Models\MitiEvent;
use App\Models\MitiFirstStep;
use App\Models\MitiMaterial;
use App\Models\MitiMaterialCategory;
use App\Models\MitiNews;
use App\Models\MitiVideo;
use App\Models\MitiVideoCategory;
use App\Models\MitiVideoProgress;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class MitiLearningTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'miti.bunny.stream.library_id' => '12345',
            'miti.bunny.stream.api_key' => 'stream-key',
            'miti.bunny.stream.embed_token_key' => 'embed-key',
        ]);
    }

    private function partner(int $rank = 0, ?int $override = null): User
    {
        $user = User::factory()->create();
        $user->forceFill(['current_rank' => $rank, 'miti_rank_override' => $override])->save();

        return $user->refresh();
    }

    public function test_locked_categories_are_listed_as_locked_and_open_ones_carry_progress(): void
    {
        $user = $this->partner(rank: 0);
        $open = MitiVideoCategory::factory()->create(['title' => 'Компания', 'sort_order' => 1]);
        $locked = MitiVideoCategory::factory()->requiresRank(1)->create(['title' => 'Лидерство', 'sort_order' => 2]);
        MitiVideoCategory::factory()->create(['is_published' => false]);
        MitiVideoCategory::factory()->create(['language' => 'uz']);
        MitiVideoCategory::factory()->media()->create();
        $videos = MitiVideo::factory()->count(2)->for($open, 'category')->create(['duration_seconds' => 100]);
        MitiVideo::factory()->for($open, 'category')->create(['status' => MitiVideoStatus::Processing]);
        MitiVideoProgress::query()->create(['user_id' => $user->id, 'video_id' => $videos[0]->id, 'watched_seconds' => 100, 'completed' => true]);

        $response = $this->actingAs($user)->getJson('/api/v1/miti/learning/categories?lang=ru')->assertOk();

        $response->assertJsonCount(2, 'categories')
            ->assertJsonPath('categories.0.id', $open->id)
            ->assertJsonPath('categories.0.can_access', true)
            ->assertJsonPath('categories.0.videos_count', 2)
            ->assertJsonPath('categories.0.completed_videos_count', 1)
            ->assertJsonPath('categories.0.progress_percent', 50)
            ->assertJsonPath('categories.0.total_duration_seconds', 200)
            ->assertJsonPath('categories.1.id', $locked->id)
            ->assertJsonPath('categories.1.can_access', false)
            ->assertJsonPath('categories.1.required_rank_code', 'leader');
    }

    public function test_playback_is_refused_for_a_locked_category_even_through_the_api(): void
    {
        $user = $this->partner(rank: 0);
        $video = MitiVideo::factory()->for(MitiVideoCategory::factory()->requiresRank(2), 'category')->create();

        $this->actingAs($user)->postJson("/api/v1/miti/videos/{$video->id}/playback?lang=ru")->assertForbidden();
        $this->actingAs($user)->putJson("/api/v1/miti/videos/{$video->id}/progress?lang=ru", ['watched_seconds' => 10, 'completed' => false])->assertForbidden();
        $this->assertDatabaseCount('miti_video_progress', 0);
    }

    public function test_playback_returns_a_short_lived_signed_player_url(): void
    {
        $user = $this->partner(rank: 3);
        $video = MitiVideo::factory()->for(MitiVideoCategory::factory()->requiresRank(3), 'category')->create(['bunny_video_id' => 'guid-1']);

        $playback = $this->actingAs($user)->postJson("/api/v1/miti/videos/{$video->id}/playback?lang=ru")->assertOk()->json('playback');

        $this->assertSame($video->id, $playback['video_id']);
        $this->assertStringStartsWith('https://player.mediadelivery.net/embed/12345/guid-1?', $playback['player_url']);
        parse_str((string) parse_url($playback['player_url'], PHP_URL_QUERY), $query);
        $this->assertSame((string) $playback['expires_at'], $query['expires']);
        $this->assertSame(hash('sha256', 'embed-key'.'guid-1'.$playback['expires_at']), $query['token']);
        $this->assertEqualsWithDelta(now()->addMinutes(15)->timestamp, $playback['expires_at'], 5);
    }

    public function test_the_override_replaces_the_partner_rank_in_both_directions_and_rank_changes_apply_at_once(): void
    {
        $video = MitiVideo::factory()->for(MitiVideoCategory::factory()->requiresRank(4), 'category')->create();
        $raised = $this->partner(rank: 0, override: 4);
        $lowered = $this->partner(rank: 9, override: 0);

        $this->actingAs($raised)->postJson("/api/v1/miti/videos/{$video->id}/playback")->assertOk();
        $this->actingAs($lowered)->postJson("/api/v1/miti/videos/{$video->id}/playback")->assertForbidden();

        $lowered->forceFill(['miti_rank_override' => null])->save();
        $this->actingAs($lowered->refresh())->postJson("/api/v1/miti/videos/{$video->id}/playback")->assertOk();
    }

    public function test_a_video_is_resolved_to_its_version_in_the_requested_language(): void
    {
        $user = $this->partner();
        $ruCategory = MitiVideoCategory::factory()->create(['language' => 'ru']);
        $uzCategory = MitiVideoCategory::factory()->create(['language' => 'uz', 'translation_group' => $ruCategory->translation_group]);
        $ru = MitiVideo::factory()->for($ruCategory, 'category')->create();
        $uz = MitiVideo::factory()->for($uzCategory, 'category')->create(['translation_group' => $ru->translation_group]);

        $this->actingAs($user)->postJson("/api/v1/miti/videos/{$ru->id}/playback?lang=uz")->assertOk()->assertJsonPath('playback.video_id', $uz->id);
        $this->actingAs($user)->getJson("/api/v1/miti/learning/categories/{$ruCategory->id}?lang=uz")->assertOk()
            ->assertJsonPath('category.id', $uzCategory->id)->assertJsonPath('videos.0.id', $uz->id);
        $this->actingAs($user)->postJson("/api/v1/miti/videos/{$ru->id}/playback?lang=kk")->assertNotFound();
        $this->actingAs($user)->getJson('/api/v1/miti/learning/categories?lang=en')->assertUnprocessable();
    }

    public function test_progress_only_grows_is_capped_to_the_duration_and_completion_sticks(): void
    {
        $user = $this->partner();
        $video = MitiVideo::factory()->create(['duration_seconds' => 300]);
        $url = "/api/v1/miti/videos/{$video->id}/progress";

        $this->actingAs($user)->putJson($url, ['watched_seconds' => 120, 'completed' => false])->assertOk()->assertJsonPath('progress.watched_seconds', 120);
        $this->actingAs($user)->putJson($url, ['watched_seconds' => 30, 'completed' => false])->assertOk()->assertJsonPath('progress.watched_seconds', 120);
        $this->actingAs($user)->putJson($url, ['watched_seconds' => 9999, 'completed' => true])->assertOk()
            ->assertJsonPath('progress.watched_seconds', 300)->assertJsonPath('progress.completed', true);
        $completedAt = MitiVideoProgress::query()->sole()->completed_at;
        $this->travel(1)->hours();
        $this->actingAs($user)->putJson($url, ['watched_seconds' => 10, 'completed' => false])->assertOk()->assertJsonPath('progress.completed', true);

        $progress = MitiVideoProgress::query()->sole();
        $this->assertSame(300, $progress->watched_seconds);
        $this->assertTrue($completedAt->equalTo($progress->completed_at));
        $this->actingAs($user)->putJson($url, ['watched_seconds' => -5, 'completed' => false])->assertUnprocessable();
    }

    public function test_continue_watching_lists_unfinished_videos_most_recent_first(): void
    {
        $user = $this->partner();
        [$first, $second, $done] = MitiVideo::factory()->count(3)->create();
        $this->actingAs($user)->putJson("/api/v1/miti/videos/{$first->id}/progress", ['watched_seconds' => 50, 'completed' => false]);
        $this->travel(1)->minutes();
        $this->actingAs($user)->putJson("/api/v1/miti/videos/{$second->id}/progress", ['watched_seconds' => 50, 'completed' => false]);
        $this->actingAs($user)->putJson("/api/v1/miti/videos/{$done->id}/progress", ['watched_seconds' => 600, 'completed' => true]);

        $this->actingAs($user)->getJson('/api/v1/miti/overview?lang=ru')->assertOk()
            ->assertJsonCount(2, 'continue_watching')
            ->assertJsonPath('continue_watching.0.id', $second->id)
            ->assertJsonPath('continue_watching.1.id', $first->id)
            ->assertJsonPath('continue_watching.0.progress.watched_seconds', 50);
    }

    public function test_first_steps_are_open_to_every_partner_and_report_overall_progress(): void
    {
        $user = $this->partner(rank: -1);
        $video = MitiVideo::factory()->for(MitiVideoCategory::factory()->requiresRank(5), 'category')->create();
        $step = MitiFirstStep::query()->create(['language' => 'ru', 'video_id' => $video->id, 'title' => 'Шаг 1', 'sort_order' => 1]);
        MitiFirstStep::query()->create(['language' => 'ru', 'video_id' => null, 'title' => 'Шаг 2', 'sort_order' => 2]);
        MitiFirstStep::query()->create(['language' => 'uz', 'video_id' => $video->id, 'title' => '1-qadam']);

        $this->actingAs($user)->postJson("/api/v1/miti/first-steps/{$step->id}/playback")->assertOk()->assertJsonPath('playback.video_id', $video->id);
        $this->actingAs($user)->putJson("/api/v1/miti/videos/{$video->id}/progress", ['watched_seconds' => 600, 'completed' => true])->assertOk();

        $this->actingAs($user)->getJson('/api/v1/miti/first-steps?lang=ru')->assertOk()
            ->assertJsonPath('total', 2)->assertJsonPath('completed', 1)->assertJsonPath('percent', 50)
            ->assertJsonPath('items.0.video.id', $video->id)->assertJsonPath('items.0.completed', true)
            ->assertJsonPath('items.1.video', null);

        $step->update(['is_active' => false]);
        $this->actingAs($user)->postJson("/api/v1/miti/first-steps/{$step->id}/playback")->assertNotFound();
    }

    public function test_locked_material_categories_are_hidden_and_their_files_refused(): void
    {
        Storage::fake('local');
        $user = $this->partner(rank: 1);
        $open = MitiMaterialCategory::factory()->create(['title' => 'Каталоги']);
        $locked = MitiMaterialCategory::factory()->create(['required_rank' => 2]);
        $file = MitiMaterial::factory()->for($open, 'category')->create(['storage_path' => 'ru/materials/a.pdf', 'original_filename' => 'Каталог.pdf']);
        $secret = MitiMaterial::factory()->for($locked, 'category')->create(['storage_path' => 'ru/materials/b.pdf']);
        MitiMaterial::factory()->for($open, 'category')->create(['is_published' => false]);
        Storage::disk('local')->put('ru/materials/a.pdf', '%PDF-1.');

        $this->actingAs($user)->getJson('/api/v1/miti/material-categories?lang=ru')->assertOk()
            ->assertJsonCount(1, 'categories')->assertJsonPath('categories.0.materials_count', 1);
        $this->actingAs($user)->getJson("/api/v1/miti/material-categories/{$locked->id}?lang=ru")->assertNotFound();
        $this->actingAs($user)->getJson("/api/v1/miti/materials/{$secret->id}/download")->assertNotFound();

        $download = $this->actingAs($user)->get("/api/v1/miti/materials/{$file->id}/download")->assertOk();
        $this->assertSame('%PDF-1.', $download->streamedContent());
        $this->assertStringContainsString('attachment', (string) $download->headers->get('content-disposition'));

        $user->forceFill(['miti_rank_override' => 2])->save();
        $this->actingAs($user->refresh())->getJson('/api/v1/miti/material-categories?lang=ru')->assertJsonCount(2, 'categories');
    }

    public function test_news_and_upcoming_events_are_listed_per_language(): void
    {
        $user = $this->partner();
        MitiNews::query()->create(['language' => 'ru', 'title' => 'Новость', 'content' => '<p>Текст <b>новости</b></p>']);
        MitiNews::query()->create(['language' => 'uz', 'title' => 'Yangilik', 'content' => '<p>Matn</p>']);
        $hidden = MitiNews::query()->create(['language' => 'ru', 'title' => 'Скрыта', 'content' => 'x', 'is_active' => false]);
        MitiEvent::query()->create(['language' => 'ru', 'title' => 'Вебинар', 'event_type' => 'online', 'starts_at' => now()->addDay(), 'join_url' => 'https://zoom.us/j/1']);
        MitiEvent::query()->create(['language' => 'ru', 'title' => 'Прошло', 'event_type' => 'offline', 'starts_at' => now()->subDays(2)]);

        $this->actingAs($user)->getJson('/api/v1/miti/news?lang=ru')->assertOk()
            ->assertJsonCount(1, 'news.data')->assertJsonPath('news.data.0.excerpt', 'Текст новости');
        $this->actingAs($user)->getJson("/api/v1/miti/news/{$hidden->id}")->assertNotFound();
        $this->actingAs($user)->getJson('/api/v1/miti/events?lang=ru')->assertOk()
            ->assertJsonCount(1, 'events.data')->assertJsonPath('events.data.0.title', 'Вебинар');
    }

    public function test_guests_cannot_use_the_learning_module(): void
    {
        $video = MitiVideo::factory()->create();

        $this->getJson('/api/v1/miti/overview')->assertUnauthorized();
        $this->postJson("/api/v1/miti/videos/{$video->id}/playback")->assertUnauthorized();
        $this->assertSame(MitiSection::Learning, $video->category->section);
    }
}
