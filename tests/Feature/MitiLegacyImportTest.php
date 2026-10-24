<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\MitiImportRun;
use App\Models\MitiVideo;
use App\Models\MitiVideoCategory;
use App\Models\MitiVideoProgress;
use App\Models\TelegramSubscriber;
use App\Models\User;
use App\Services\Migration\MitiLegacyImporter;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class MitiLegacyImportTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $uzUser;

    private User $kzUser;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        foreach (['legacy_uz', 'legacy_kz'] as $name) {
            config(["database.connections.$name" => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
            DB::purge($name);
            $db = DB::connection($name);
            $db->statement('CREATE TABLE users (id INTEGER PRIMARY KEY, id_telegram TEXT, rank_override INTEGER)');
            $db->statement('CREATE TABLE languages (id INTEGER PRIMARY KEY, code TEXT)');
            $db->statement('CREATE TABLE video_categories (id INTEGER PRIMARY KEY, translation_group_id INTEGER, bunny_collection_id TEXT, section TEXT, language_id INTEGER, title TEXT, description TEXT, required_status INTEGER, sort_order INTEGER, is_published INTEGER, created_by INTEGER, updated_by INTEGER, preview_url TEXT, created_at TEXT, updated_at TEXT)');
            $db->statement('CREATE TABLE videos (id INTEGER PRIMARY KEY, translation_group_id INTEGER, category_id INTEGER, bunny_video_id TEXT, title TEXT, description TEXT, duration_seconds INTEGER, sort_order INTEGER, status TEXT, is_published INTEGER, thumbnail_url TEXT, preview_url TEXT, created_by INTEGER, updated_by INTEGER, created_at TEXT, updated_at TEXT, deleted_at TEXT)');
            $db->statement('CREATE TABLE user_video_progress (user_id INTEGER, video_id INTEGER, watched_seconds INTEGER, completed INTEGER, completed_at TEXT, updated_at TEXT)');
            $db->statement('CREATE TABLE material_categories (id INTEGER PRIMARY KEY, translation_group_id INTEGER, language_id INTEGER, title TEXT, description TEXT, required_status INTEGER, sort_order INTEGER, is_published INTEGER, created_by INTEGER, updated_by INTEGER, created_at TEXT, updated_at TEXT)');
            $db->statement('CREATE TABLE materials (id INTEGER PRIMARY KEY, category_id INTEGER, title TEXT, description TEXT, original_filename TEXT, storage_filename TEXT, storage_path TEXT, file_extension TEXT, mime_type TEXT, file_size INTEGER, sort_order INTEGER, is_published INTEGER, created_by INTEGER, updated_by INTEGER, created_at TEXT, updated_at TEXT)');
            $db->statement('CREATE TABLE first_steps (id INTEGER PRIMARY KEY, language_id INTEGER, video_id INTEGER, title TEXT, description TEXT, sort_order INTEGER, is_active INTEGER, created_at INTEGER, updated_at INTEGER, deleted_at INTEGER)');
            $db->statement('CREATE TABLE news (id INTEGER PRIMARY KEY, author_id INTEGER, title TEXT, content TEXT, preview TEXT, is_active INTEGER, created_at INTEGER, updated_at INTEGER, deleted_at INTEGER, language_id INTEGER)');
            $db->statement('CREATE TABLE events (id INTEGER PRIMARY KEY, author_id INTEGER, title TEXT, event_type TEXT, event_at INTEGER, join_url TEXT, is_active INTEGER, created_at INTEGER, updated_at INTEGER, deleted_at INTEGER, language_id INTEGER)');
            $db->statement('CREATE TABLE miti_telegram_users (id INTEGER PRIMARY KEY, telegram_user_id INTEGER, chat_id INTEGER, username TEXT, first_name TEXT, last_name TEXT, language_code TEXT, is_active INTEGER, started_at TEXT, last_started_at TEXT, blocked_at TEXT, created_at TEXT, updated_at TEXT)');
            $db->statement('CREATE TABLE miti_broadcasts (id INTEGER PRIMARY KEY, text TEXT, file_path TEXT, file_name TEXT, file_mime TEXT, file_size INTEGER, file_kind TEXT, telegram_file_id TEXT, status TEXT, total_recipients INTEGER, sent_count INTEGER, failed_count INTEGER, last_error TEXT, created_by INTEGER, started_at TEXT, completed_at TEXT, created_at TEXT, updated_at TEXT)');
        }

        $this->uzUser = User::factory()->create();
        $this->kzUser = User::factory()->create(['market' => 'KZ']);
        DB::table('legacy_user_mappings')->insert([
            ['market' => 'UZ', 'legacy_user_id' => 10, 'legacy_key' => 1010, 'user_id' => $this->uzUser->id],
            ['market' => 'KZ', 'legacy_user_id' => 10, 'legacy_key' => 2010, 'user_id' => $this->kzUser->id],
        ]);

        foreach (['uz', 'kz'] as $market) {
            $legacy = DB::connection('legacy_'.$market);
            $legacy->table('users')->insert([['id' => 10, 'id_telegram' => '700100', 'rank_override' => $market === 'uz' ? 6 : null], ['id' => 11, 'id_telegram' => null, 'rank_override' => null]]);
            $legacy->table('languages')->insert([['id' => 1, 'code' => 'ru'], ['id' => 2, 'code' => 'uz'], ['id' => 9, 'code' => 'en']]);
            $legacy->table('video_categories')->insert([
                ['id' => 1, 'translation_group_id' => 1, 'bunny_collection_id' => 'c-1', 'section' => 'learning', 'language_id' => 1, 'title' => 'О компании', 'description' => null, 'required_status' => -1, 'sort_order' => 1, 'is_published' => 1, 'created_by' => 10, 'updated_by' => 10, 'preview_url' => '/sys/upfile/category-previews/a.webp', 'created_at' => '2026-09-01 10:00:00', 'updated_at' => '2026-09-01 10:00:00'],
                ['id' => 2, 'translation_group_id' => 1, 'bunny_collection_id' => 'c-2', 'section' => 'learning', 'language_id' => 2, 'title' => 'Kompaniya haqida', 'description' => null, 'required_status' => -1, 'sort_order' => 1, 'is_published' => 1, 'created_by' => 10, 'updated_by' => 10, 'preview_url' => null, 'created_at' => '2026-09-01 10:00:00', 'updated_at' => '2026-09-01 10:00:00'],
                ['id' => 3, 'translation_group_id' => 3, 'bunny_collection_id' => 'c-3', 'section' => 'media', 'language_id' => 9, 'title' => 'English', 'description' => null, 'required_status' => 2, 'sort_order' => 1, 'is_published' => 1, 'created_by' => 99, 'updated_by' => 99, 'preview_url' => null, 'created_at' => '2026-09-01 10:00:00', 'updated_at' => '2026-09-01 10:00:00'],
            ]);
            $legacy->table('videos')->insert([
                ['id' => 5, 'translation_group_id' => 5, 'category_id' => 1, 'bunny_video_id' => 'v-5', 'title' => 'Урок', 'description' => null, 'duration_seconds' => 300, 'sort_order' => 1, 'status' => 'ready', 'is_published' => 1, 'thumbnail_url' => 'https://cdn/5.jpg', 'preview_url' => null, 'created_by' => 10, 'updated_by' => null, 'created_at' => '2026-09-02 10:00:00', 'updated_at' => '2026-09-02 10:00:00', 'deleted_at' => null],
                ['id' => 6, 'translation_group_id' => 5, 'category_id' => 2, 'bunny_video_id' => 'v-6', 'title' => 'Dars', 'description' => null, 'duration_seconds' => 300, 'sort_order' => 1, 'status' => 'ready', 'is_published' => 1, 'thumbnail_url' => null, 'preview_url' => null, 'created_by' => 10, 'updated_by' => null, 'created_at' => '2026-09-02 10:00:00', 'updated_at' => '2026-09-02 10:00:00', 'deleted_at' => null],
                ['id' => 7, 'translation_group_id' => null, 'category_id' => 1, 'bunny_video_id' => 'v-7', 'title' => 'Удалён', 'description' => null, 'duration_seconds' => 60, 'sort_order' => 2, 'status' => 'ready', 'is_published' => 0, 'thumbnail_url' => null, 'preview_url' => null, 'created_by' => 10, 'updated_by' => null, 'created_at' => '2026-09-02 10:00:00', 'updated_at' => '2026-09-02 10:00:00', 'deleted_at' => '2026-09-03 10:00:00'],
            ]);
            $legacy->table('material_categories')->insert(['id' => 1, 'translation_group_id' => 1, 'language_id' => 1, 'title' => 'Материалы', 'description' => null, 'required_status' => 0, 'sort_order' => 0, 'is_published' => 1, 'created_by' => null, 'updated_by' => null, 'created_at' => '2026-09-01 10:00:00', 'updated_at' => '2026-09-01 10:00:00']);
            $legacy->table('materials')->insert(['id' => 1, 'category_id' => 1, 'title' => 'Каталог', 'description' => null, 'original_filename' => 'Каталог.pdf', 'storage_filename' => 'x.pdf', 'storage_path' => 'ru/materialy/x.pdf', 'file_extension' => 'pdf', 'mime_type' => 'application/pdf', 'file_size' => 1000, 'sort_order' => 0, 'is_published' => 1, 'created_by' => null, 'updated_by' => null, 'created_at' => '2026-09-01 10:00:00', 'updated_at' => '2026-09-01 10:00:00']);
            $legacy->table('first_steps')->insert(['id' => 1, 'language_id' => 1, 'video_id' => 5, 'title' => 'Шаг 1', 'description' => null, 'sort_order' => 1, 'is_active' => 1, 'created_at' => 1756700000, 'updated_at' => 1756700000, 'deleted_at' => null]);
            $legacy->table('news')->insert(['id' => 1, 'author_id' => 10, 'title' => 'Новость', 'content' => '<p>Текст<script>x</script></p>', 'preview' => '/sys/upfile/news/n.png', 'is_active' => 1, 'created_at' => 1756700000, 'updated_at' => 1756700000, 'deleted_at' => null, 'language_id' => 1]);
            $legacy->table('events')->insert(['id' => 1, 'author_id' => 10, 'title' => 'Вебинар', 'event_type' => 'online', 'event_at' => 1893456000, 'join_url' => 'https://zoom.us/j/1', 'is_active' => 1, 'created_at' => 1756700000, 'updated_at' => 1756700000, 'deleted_at' => null, 'language_id' => 1]);
        }
        DB::connection('legacy_uz')->table('user_video_progress')->insert([
            ['user_id' => 10, 'video_id' => 5, 'watched_seconds' => 120, 'completed' => 0, 'completed_at' => null, 'updated_at' => '2026-09-05 12:00:00'],
            ['user_id' => 10, 'video_id' => 7, 'watched_seconds' => 60, 'completed' => 1, 'completed_at' => '2026-09-03 09:00:00', 'updated_at' => '2026-09-03 09:00:00'],
            ['user_id' => 404, 'video_id' => 5, 'watched_seconds' => 10, 'completed' => 0, 'completed_at' => null, 'updated_at' => '2026-09-05 12:00:00'],
        ]);
        DB::connection('legacy_kz')->table('user_video_progress')->insert(['user_id' => 10, 'video_id' => 6, 'watched_seconds' => 300, 'completed' => 1, 'completed_at' => '2026-09-06 08:00:00', 'updated_at' => '2026-09-06 08:00:00']);
        DB::connection('legacy_uz')->table('miti_telegram_users')->insert(['id' => 1, 'telegram_user_id' => 700100, 'chat_id' => 700100, 'username' => 'ali', 'first_name' => 'Ali', 'last_name' => null, 'language_code' => 'uz', 'is_active' => 1, 'started_at' => '2026-09-01 10:00:00', 'last_started_at' => '2026-09-01 10:00:00', 'blocked_at' => null, 'created_at' => '2026-09-01 10:00:00', 'updated_at' => '2026-09-01 10:00:00']);
    }

    public function test_import_preserves_content_relationships_progress_and_access(): void
    {
        $assets = sys_get_temp_dir().'/miti-assets-'.uniqid();
        File::ensureDirectoryExists($assets.'/sys/upfile/category-previews');
        File::put($assets.'/sys/upfile/category-previews/a.webp', 'webp');

        $report = (new MitiLegacyImporter(steps: array_values(array_diff(MitiLegacyImporter::STEPS, ['telegram-links'])), assetsPath: $assets))->run();

        $this->assertSame(['source' => 3, 'inserted' => 2, 'updated' => 0, 'kept_existing' => 0, 'skipped' => 1], $report['video_categories']);
        $ru = MitiVideoCategory::query()->where('legacy_id', 1)->sole();
        $uz = MitiVideoCategory::query()->where('legacy_id', 2)->sole();
        $this->assertSame($ru->translation_group, $uz->translation_group);
        $this->assertSame($this->uzUser->id, (int) $ru->created_by);
        $this->assertSame('miti/legacy/category-previews/a.webp', $ru->preview_path);
        Storage::disk('public')->assertExists('miti/legacy/category-previews/a.webp');

        $lesson = MitiVideo::query()->where('legacy_id', 5)->sole();
        $this->assertSame($lesson->translation_group, MitiVideo::query()->where('legacy_id', 6)->sole()->translation_group);
        $this->assertTrue(MitiVideo::withTrashed()->where('legacy_id', 7)->sole()->trashed());
        $this->assertSame('2026-09-02 05:00:00', $lesson->created_at->utc()->toDateTimeString());

        $this->assertDatabaseHas('miti_materials', ['legacy_id' => 1, 'disk' => 'bunny', 'storage_path' => 'ru/materialy/x.pdf']);
        $this->assertDatabaseHas('miti_first_steps', ['legacy_id' => 1, 'video_id' => $lesson->id]);
        $this->assertDatabaseHas('miti_news', ['legacy_id' => 1, 'content' => '<p>Текст</p>', 'preview_path' => null]);
        $this->assertDatabaseHas('miti_events', ['legacy_id' => 1, 'event_type' => 'online']);

        $this->assertSame(['source' => 3, 'merged' => 2, 'skipped_user' => 1, 'skipped_video' => 0], $report['UZ.progress']);
        $progress = MitiVideoProgress::query()->where('user_id', $this->uzUser->id)->where('video_id', $lesson->id)->sole();
        $this->assertSame(120, $progress->watched_seconds);
        $this->assertTrue(MitiVideoProgress::query()->where('user_id', $this->kzUser->id)->sole()->completed);
        $this->assertSame(6, $this->uzUser->refresh()->miti_rank_override);
        $this->assertNull($this->kzUser->refresh()->miti_rank_override);

        $subscriber = TelegramSubscriber::query()->sole();
        $this->assertSame(['legacy_miti', true], [$subscriber->source, $subscriber->is_active]);
        $this->assertNull($this->uzUser->telegram_user_id);
        $this->assertSame(0, $report['verification']['progress_orphans']['target']);
        $this->assertSame('completed', MitiImportRun::query()->sole()->status);
    }

    public function test_reruns_add_nothing_and_never_shrink_newer_progress_or_overrides(): void
    {
        $steps = array_values(array_diff(MitiLegacyImporter::STEPS, ['telegram-links']));
        (new MitiLegacyImporter(steps: $steps))->run();
        $lesson = MitiVideo::query()->where('legacy_id', 5)->sole();
        $lesson->update(['title' => 'Изменено в новой админке']);
        MitiVideoProgress::query()->where('user_id', $this->uzUser->id)->where('video_id', $lesson->id)->update(['watched_seconds' => 280]);
        $this->uzUser->forceFill(['miti_rank_override' => 2])->save();

        $report = (new MitiLegacyImporter(steps: $steps))->run();

        $this->assertSame(['source' => 3, 'inserted' => 0, 'updated' => 0, 'kept_existing' => 3, 'skipped' => 0], $report['videos']);
        $this->assertSame('Изменено в новой админке', $lesson->refresh()->title);
        $this->assertSame(280, MitiVideoProgress::query()->where('user_id', $this->uzUser->id)->where('video_id', $lesson->id)->value('watched_seconds'));
        $this->assertSame(2, $this->uzUser->refresh()->miti_rank_override);
        $this->assertSame(3, MitiVideoProgress::query()->count());
        $this->assertSame(1, TelegramSubscriber::query()->count());
    }

    public function test_a_dry_run_writes_nothing_but_its_audit_record(): void
    {
        $report = (new MitiLegacyImporter(dryRun: true))->run();

        $this->assertSame(3, $report['videos']['inserted']);
        $this->assertDatabaseCount('miti_videos', 0);
        $this->assertDatabaseCount('miti_video_progress', 0);
        $this->assertNull($this->uzUser->refresh()->telegram_user_id);
        $this->assertTrue(MitiImportRun::query()->sole()->dry_run);
    }

    public function test_telegram_links_are_opt_in_and_only_for_ids_owned_by_one_account(): void
    {
        $report = (new MitiLegacyImporter(steps: ['telegram-links']))->run();

        // Legacy user 10 holds the same Telegram id in both markets: ambiguous, not linked.
        $this->assertSame(['ambiguous' => 1], $report['telegram_links']);
        DB::connection('legacy_kz')->table('users')->where('id', 10)->update(['id_telegram' => null]);

        $report = (new MitiLegacyImporter(steps: ['telegram-links']))->run();

        $this->assertSame(['linked' => 1], $report['telegram_links']);
        $this->assertSame(700100, $this->uzUser->refresh()->telegram_user_id);
    }
}
