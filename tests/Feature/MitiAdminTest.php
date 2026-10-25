<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\MitiVideoStatus;
use App\Models\MitiMaterial;
use App\Models\MitiMaterialCategory;
use App\Models\MitiVideo;
use App\Models\MitiVideoCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class MitiAdminTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'miti.bunny.stream.library_id' => '12345',
            'miti.bunny.stream.api_key' => 'stream-key',
            'miti.bunny.stream.webhook_secret' => 'hook-secret',
            'miti.materials_disk' => 'local',
        ]);
        Http::preventStrayRequests();
    }

    private function manager(): User
    {
        return User::factory()->create(['role' => 'manager']);
    }

    public function test_only_administrators_and_managers_manage_miti(): void
    {
        $this->getJson('/api/v1/admin/miti/users')->assertUnauthorized();
        $this->actingAs(User::factory()->create())->getJson('/api/v1/admin/miti/learning/categories')->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'accountant']))->getJson('/api/v1/admin/miti/broadcasts')->assertForbidden();
        $this->actingAs($this->manager())->getJson('/api/v1/admin/miti/learning/categories')->assertOk();
        $this->actingAs(User::factory()->create(['role' => 'admin']))->getJson('/api/v1/admin/miti/media/categories')->assertOk();
    }

    public function test_upload_session_creates_the_collection_and_bunny_video_and_signs_tus(): void
    {
        Http::fake([
            'video.bunnycdn.com/library/12345/collections' => Http::response(['guid' => 'collection-1']),
            'video.bunnycdn.com/library/12345/videos' => Http::response(['guid' => 'video-guid']),
        ]);
        $admin = $this->manager();
        $category = $this->actingAs($admin)->postJson('/api/v1/admin/miti/learning/categories', [
            'language' => 'ru', 'title' => 'О компании', 'required_rank' => 0, 'is_published' => true,
        ])->assertCreated()->assertJsonPath('category.bunny_collection_id', null)->json('category');
        Http::assertNothingSent();

        $response = $this->actingAs($admin)->postJson('/api/v1/admin/miti/learning/videos/upload-session', [
            'category_id' => $category['id'], 'title' => 'Урок 1', 'is_published' => true,
        ])->assertCreated();

        $upload = $response->json('upload');
        $this->assertSame('https://video.bunnycdn.com/tusupload', $upload['endpoint']);
        $this->assertSame(hash('sha256', '12345'.'stream-key'.$upload['authorization_expire'].'video-guid'), $upload['authorization_signature']);
        $response->assertJsonPath('video.status', 'created')->assertJsonPath('video.bunny_video_id', 'video-guid');
        $this->assertSame('collection-1', MitiVideoCategory::query()->find($category['id'])->bunny_collection_id);
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://video.bunnycdn.com/library/12345/videos'
            && $request['collectionId'] === 'collection-1' && $request->header('AccessKey')[0] === 'stream-key');
        $this->actingAs($admin)->postJson('/api/v1/admin/miti/media/videos/upload-session', ['category_id' => $category['id'], 'title' => 'x'])->assertUnprocessable();
    }

    public function test_bunny_webhook_must_be_signed_and_updates_the_video(): void
    {
        $video = MitiVideo::factory()->create(['bunny_video_id' => 'guid-7', 'status' => MitiVideoStatus::Processing, 'duration_seconds' => 0]);
        Http::fake(['video.bunnycdn.com/library/12345/videos/guid-7' => Http::response(['status' => 4, 'length' => 321, 'thumbnailUrl' => 'https://cdn/thumb.jpg'])]);
        $body = json_encode(['VideoLibraryId' => 12345, 'VideoGuid' => 'guid-7', 'Status' => 3]);
        $headers = ['X-BunnyStream-Signature-Version' => 'v1', 'X-BunnyStream-Signature-Algorithm' => 'hmac-sha256', 'CONTENT_TYPE' => 'application/json'];

        $this->call('POST', '/api/bunny/stream-webhook', [], [], [], $this->serverHeaders([...$headers, 'X-BunnyStream-Signature' => 'bad']), $body)->assertUnauthorized();
        $this->call('POST', '/api/bunny/stream-webhook', [], [], [], $this->serverHeaders([...$headers, 'X-BunnyStream-Signature' => hash_hmac('sha256', $body, 'hook-secret')]), $body)->assertNoContent();

        $video->refresh();
        $this->assertSame(MitiVideoStatus::Ready, $video->status);
        $this->assertSame(321, $video->duration_seconds);
        $this->assertSame('https://cdn/thumb.jpg', $video->thumbnail_url);
    }

    public function test_translations_link_one_version_per_language_and_unlink(): void
    {
        $admin = $this->manager();
        $ru = MitiVideoCategory::factory()->create(['language' => 'ru']);
        $uz = MitiVideoCategory::factory()->create(['language' => 'uz']);
        $otherRu = MitiVideoCategory::factory()->create(['language' => 'ru']);
        $media = MitiVideoCategory::factory()->media()->create(['language' => 'kk']);
        $base = '/api/v1/admin/miti/learning/categories/';

        $this->actingAs($admin)->postJson($base.$ru->id.'/translations', ['target_id' => $otherRu->id])->assertUnprocessable()->assertJsonValidationErrors('target_id');
        $this->actingAs($admin)->postJson($base.$ru->id.'/translations', ['target_id' => $media->id])->assertNotFound();
        $this->actingAs($admin)->postJson($base.$ru->id.'/translations', ['target_id' => $uz->id])->assertOk()->assertJsonCount(2, 'translations');
        $this->assertSame($ru->translation_group, $uz->refresh()->translation_group);

        $ruVideo = MitiVideo::factory()->for($ru, 'category')->create();
        $uzVideo = MitiVideo::factory()->for($uz, 'category')->create();
        $strayVideo = MitiVideo::factory()->for($otherRu, 'category')->create();
        $videos = '/api/v1/admin/miti/learning/videos/';
        $this->actingAs($admin)->postJson($videos.$ruVideo->id.'/translations', ['target_id' => $strayVideo->id])->assertUnprocessable();
        $this->actingAs($admin)->postJson($videos.$ruVideo->id.'/translations', ['target_id' => $uzVideo->id])->assertOk();
        $this->assertSame($ruVideo->translation_group, $uzVideo->refresh()->translation_group);

        $this->actingAs($admin)->deleteJson($base.$uz->id.'/translations')->assertOk()->assertJsonCount(1, 'translations');
        $this->assertNotSame($ru->translation_group, $uz->refresh()->translation_group);
    }

    public function test_a_category_with_videos_cannot_be_deleted_and_deleting_a_video_removes_it_from_bunny(): void
    {
        Http::fake(['video.bunnycdn.com/*' => Http::response([], 200)]);
        $admin = $this->manager();
        $video = MitiVideo::factory()->create();
        $category = $video->category;

        $this->actingAs($admin)->deleteJson("/api/v1/admin/miti/learning/categories/{$category->id}")->assertUnprocessable();
        $this->actingAs($admin)->deleteJson("/api/v1/admin/miti/learning/videos/{$video->id}")->assertNoContent();
        $this->assertSoftDeleted($video);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE' && str_ends_with($request->url(), '/videos/'.$video->bunny_video_id));
        $this->actingAs($admin)->deleteJson("/api/v1/admin/miti/learning/categories/{$category->id}")->assertNoContent();
        $this->assertModelMissing($category);
    }

    public function test_materials_are_uploaded_replaced_and_deleted_on_the_configured_disk(): void
    {
        Storage::fake('local');
        $admin = $this->manager();
        $category = MitiMaterialCategory::factory()->create(['language' => 'uz']);

        $material = $this->actingAs($admin)->post('/api/v1/admin/miti/materials', [
            'category_id' => $category->id, 'title' => 'Katalog', 'is_published' => '1',
            'file' => UploadedFile::fake()->create('katalog.pdf', 20, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertCreated()->json('material');
        $stored = MitiMaterial::query()->findOrFail($material['id']);
        $this->assertStringStartsWith('uz/materials/', $stored->storage_path);
        Storage::disk('local')->assertExists($stored->storage_path);

        $this->actingAs($admin)->post("/api/v1/admin/miti/materials/{$stored->id}", ['file' => UploadedFile::fake()->create('v2.pdf', 5, 'application/pdf')], ['Accept' => 'application/json'])->assertOk();
        Storage::disk('local')->assertMissing($stored->storage_path);
        $replaced = $stored->refresh()->storage_path;
        Storage::disk('local')->assertExists($replaced);

        $this->actingAs($admin)->deleteJson("/api/v1/admin/miti/material-categories/{$category->id}")->assertUnprocessable();
        $this->actingAs($admin)->deleteJson("/api/v1/admin/miti/materials/{$stored->id}")->assertNoContent();
        Storage::disk('local')->assertMissing($replaced);
    }

    public function test_first_steps_events_and_rank_overrides_are_validated(): void
    {
        $admin = $this->manager();
        $video = MitiVideo::factory()->create();
        $draft = MitiVideo::factory()->create(['is_published' => false]);

        $this->actingAs($admin)->postJson('/api/v1/admin/miti/first-steps', ['language' => 'ru', 'video_id' => $draft->id, 'title' => 'Шаг'])->assertJsonValidationErrors('video_id');
        $this->actingAs($admin)->postJson('/api/v1/admin/miti/first-steps', ['language' => 'uz', 'video_id' => $video->id, 'title' => 'Qadam'])->assertJsonValidationErrors('video_id');
        $this->actingAs($admin)->postJson('/api/v1/admin/miti/first-steps', ['language' => 'ru', 'video_id' => $video->id, 'title' => 'Шаг 1'])->assertCreated();
        $this->actingAs($admin)->getJson('/api/v1/admin/miti/first-steps/video-options?language=ru')->assertOk()->assertJsonCount(1, 'videos');

        $this->actingAs($admin)->postJson('/api/v1/admin/miti/events', ['language' => 'ru', 'title' => 'Вебинар', 'event_type' => 'online', 'starts_at' => now()->addDay()->toISOString()])->assertJsonValidationErrors('join_url');
        $this->actingAs($admin)->postJson('/api/v1/admin/miti/events', ['language' => 'ru', 'title' => 'Встреча', 'event_type' => 'offline', 'starts_at' => '2026-11-05T19:00:00+05:00'])
            ->assertCreated()->assertJsonPath('event.starts_at', '2026-11-05T14:00:00.000000Z');

        $partner = User::factory()->create();
        $this->actingAs($admin)->patchJson("/api/v1/admin/miti/users/{$partner->id}/rank-override", ['rank' => 5])->assertOk()
            ->assertJsonPath('user.effective_rank', 5)->assertJsonPath('user.effective_rank_code', 'platinum');
        $this->actingAs($admin)->patchJson("/api/v1/admin/miti/users/{$partner->id}/rank-override", ['rank' => -1])->assertUnprocessable();
        $this->actingAs($admin)->patchJson("/api/v1/admin/miti/users/{$partner->id}/rank-override", ['rank' => null])->assertOk()->assertJsonPath('user.rank_override', null);
    }

    public function test_news_html_is_sanitized(): void
    {
        $this->actingAs($this->manager())->postJson('/api/v1/admin/miti/news', [
            'language' => 'ru', 'title' => 'Новость', 'content' => '<p onclick="x()">Привет<script>alert(1)</script></p>',
        ])->assertCreated()->assertJsonPath('news.content', '<p>Привет</p>');
    }

    /** @param array<string, string> $headers */
    private function serverHeaders(array $headers): array
    {
        $server = [];
        foreach ($headers as $name => $value) {
            $server[$name === 'CONTENT_TYPE' ? $name : 'HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }

        return $server;
    }
}
