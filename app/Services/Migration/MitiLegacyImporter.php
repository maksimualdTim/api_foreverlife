<?php

declare(strict_types=1);

namespace App\Services\Migration;

use App\Enums\MitiSection;
use App\Enums\MitiVideoStatus;
use App\Models\MitiImportRun;
use App\Services\Miti\Bunny\MaterialStorage;
use App\Services\RichTextSanitizer;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Ramsey\Uuid\Uuid;
use RuntimeException;
use Throwable;

/**
 * Imports the legacy MITI data (MySQL, UZ and KZ) into PostgreSQL.
 *
 * - Content (categories, videos, materials, first steps, news, events) is
 *   mastered in UZ and copied hourly to KZ with the same ids, so it is read
 *   from one connection; the KZ copy is only compared.
 * - Progress, rank overrides and bot subscribers are per market and mapped
 *   to Laravel users through legacy_user_mappings.
 * - Every row keeps its legacy id: re-running inserts only what is missing
 *   (or refreshes it with $updateExisting). Progress merges and never shrinks.
 * - Writes happen in small transactions; a dry run does everything inside
 *   one transaction and rolls it back. The legacy databases are only read.
 */
final class MitiLegacyImporter
{
    public const STEPS = ['content', 'assets', 'progress', 'overrides', 'subscribers', 'broadcasts', 'telegram-links'];

    private const CHUNK = 500;

    private const UUID_NAMESPACE = '6f1b5c8e-6a0c-4b9a-9c1e-2b7d1e0f4a11';

    private Connection $target;

    private Closure $logger;

    /** @var array<string, array<string, int>> */
    private array $report = [];

    /** @var array<string, array<int, int>> market => legacy user id => user id */
    private array $userMaps = [];

    /** @var array<int, string> legacy language id => code */
    private array $languages = [];

    /**
     * @param  list<string>  $steps
     */
    public function __construct(
        private readonly array $steps = self::STEPS,
        private readonly bool $dryRun = false,
        private readonly bool $updateExisting = false,
        private readonly bool $checkFiles = false,
        private readonly ?string $assetsPath = null,
        private readonly ?string $assetsBaseUrl = null,
    ) {
        $this->target = DB::connection('pgsql');
        $this->logger = static function (): void {};
    }

    /** @return array<string, array<string, int>> */
    public function run(?callable $logger = null): array
    {
        if ($logger !== null) {
            $this->logger = Closure::fromCallable($logger);
        }
        $run = MitiImportRun::query()->create([
            'dry_run' => $this->dryRun,
            'status' => 'running',
            'options' => ['steps' => $this->steps, 'update_existing' => $this->updateExisting, 'check_files' => $this->checkFiles,
                'assets_path' => $this->assetsPath, 'assets_base_url' => $this->assetsBaseUrl],
            'started_at' => now(),
        ]);
        $this->log(sprintf('Import run #%d%s: %s', $run->id, $this->dryRun ? ' (dry run, nothing is kept)' : '', implode(', ', $this->steps)));

        try {
            if ($this->dryRun) {
                $this->target->beginTransaction();
            }
            $this->execute();
            $this->verify();
            if ($this->dryRun) {
                $this->target->rollBack();
            }
            $run->update(['status' => 'completed', 'report' => $this->report, 'finished_at' => now()]);
        } catch (Throwable $exception) {
            while ($this->target->transactionLevel() > 0) {
                $this->target->rollBack();
            }
            $run->update(['status' => 'failed', 'report' => $this->report, 'error' => $exception->getMessage(), 'finished_at' => now()]);
            $this->log('FAILED: '.$exception->getMessage());

            throw $exception;
        }

        return $this->report;
    }

    private function execute(): void
    {
        $content = $this->legacy((string) config('miti.legacy.content_connection'));
        $this->languages = collect($content->select('SELECT id, code FROM languages'))->mapWithKeys(fn (object $row): array => [(int) $row->id => strtolower((string) $row->code)])->all();
        $unsupported = array_diff($this->languages, config('miti.languages'));
        if ($unsupported !== []) {
            $this->log('WARNING: legacy content languages not in MITI_CONTENT_LANGUAGES are skipped: '.implode(', ', $unsupported));
        }

        if ($this->enabled('content')) {
            $this->importVideoCategories($content);
            $this->importVideos($content);
            $this->importMaterialCategories($content);
            $this->importMaterials($content);
            $this->importFirstSteps($content);
            $this->importNews($content);
            $this->importEvents($content);
            $this->compareMarketCopies($content);
        }
        if ($this->enabled('assets')) {
            $this->importAssets($content);
        }
        foreach ($this->sources() as $market => $connection) {
            $legacy = $this->legacy($connection);
            if ($this->enabled('progress')) {
                $this->importProgress($legacy, $market);
            }
            if ($this->enabled('overrides')) {
                $this->importOverrides($legacy, $market);
            }
            if ($this->enabled('subscribers')) {
                $this->importSubscribers($legacy, $market);
            }
            if ($this->enabled('broadcasts')) {
                $this->importBroadcasts($legacy, $market);
            }
        }
        if ($this->enabled('telegram-links')) {
            $this->importTelegramLinks();
        }
    }

    private function importVideoCategories(Connection $legacy): void
    {
        $rows = $legacy->select('SELECT * FROM video_categories ORDER BY id');
        $this->upsert('video_categories', 'miti_video_categories', $rows, function (object $row): ?array {
            $language = $this->language((int) $row->language_id);
            $section = MitiSection::tryFrom((string) $row->section);
            if ($language === null || $section === null) {
                return null;
            }

            return [
                'section' => $section->value,
                'language' => $language,
                'translation_group' => $this->group('video_category', $row->translation_group_id ?? $row->id),
                'title' => (string) $row->title,
                'description' => $row->description,
                'required_rank' => max(-1, min(9, (int) $row->required_status)),
                'sort_order' => (int) $row->sort_order,
                'is_published' => (bool) $row->is_published,
                'bunny_collection_id' => $row->bunny_collection_id ?: null,
                'created_by' => $this->user('UZ', $row->created_by ?? null),
                'updated_by' => $this->user('UZ', $row->updated_by ?? null),
                'created_at' => $this->time($row->created_at),
                'updated_at' => $this->time($row->updated_at),
            ];
        });
    }

    private function importVideos(Connection $legacy): void
    {
        $categories = $this->idMap('miti_video_categories');
        $rows = $legacy->select('SELECT * FROM videos ORDER BY id');
        $this->upsert('videos', 'miti_videos', $rows, function (object $row) use ($categories): ?array {
            $categoryId = $categories[(int) $row->category_id] ?? null;
            if ($categoryId === null) {
                return null;
            }

            return [
                'category_id' => $categoryId,
                'translation_group' => $this->group('video', $row->translation_group_id ?? $row->id),
                'bunny_video_id' => (string) $row->bunny_video_id,
                'title' => (string) $row->title,
                'description' => $row->description,
                'duration_seconds' => max(0, (int) $row->duration_seconds),
                'sort_order' => (int) $row->sort_order,
                'status' => (MitiVideoStatus::tryFrom((string) $row->status) ?? MitiVideoStatus::Processing)->value,
                'is_published' => (bool) $row->is_published,
                'thumbnail_url' => $row->thumbnail_url ?: null,
                'created_by' => $this->user('UZ', $row->created_by ?? null),
                'updated_by' => $this->user('UZ', $row->updated_by ?? null),
                'created_at' => $this->time($row->created_at),
                'updated_at' => $this->time($row->updated_at),
                'deleted_at' => $this->time($row->deleted_at),
            ];
        });
    }

    private function importMaterialCategories(Connection $legacy): void
    {
        $rows = $legacy->select('SELECT * FROM material_categories ORDER BY id');
        $this->upsert('material_categories', 'miti_material_categories', $rows, function (object $row): ?array {
            $language = $this->language((int) $row->language_id);
            if ($language === null) {
                return null;
            }

            return [
                'language' => $language,
                'translation_group' => $this->group('material_category', $row->translation_group_id ?? $row->id),
                'title' => (string) $row->title,
                'description' => $row->description,
                'required_rank' => max(-1, min(9, (int) $row->required_status)),
                'sort_order' => (int) $row->sort_order,
                'is_published' => (bool) $row->is_published,
                'created_by' => $this->user('UZ', $row->created_by ?? null),
                'updated_by' => $this->user('UZ', $row->updated_by ?? null),
                'created_at' => $this->time($row->created_at),
                'updated_at' => $this->time($row->updated_at),
            ];
        });
    }

    private function importMaterials(Connection $legacy): void
    {
        $categories = $this->idMap('miti_material_categories');
        $rows = $legacy->select('SELECT * FROM materials ORDER BY id');
        $this->upsert('materials', 'miti_materials', $rows, function (object $row) use ($categories): ?array {
            $categoryId = $categories[(int) $row->category_id] ?? null;
            if ($categoryId === null) {
                return null;
            }

            return [
                'category_id' => $categoryId,
                'title' => (string) $row->title,
                'description' => $row->description,
                'original_filename' => (string) $row->original_filename,
                // The files stay in the Bunny Storage zone the legacy API used.
                'disk' => 'bunny',
                'storage_path' => ltrim((string) $row->storage_path, '/'),
                'file_extension' => (string) $row->file_extension,
                'mime_type' => (string) $row->mime_type,
                'file_size' => max(0, (int) $row->file_size),
                'sort_order' => (int) $row->sort_order,
                'is_published' => (bool) $row->is_published,
                'created_by' => $this->user('UZ', $row->created_by ?? null),
                'updated_by' => $this->user('UZ', $row->updated_by ?? null),
                'created_at' => $this->time($row->created_at),
                'updated_at' => $this->time($row->updated_at),
            ];
        });

        if ($this->checkFiles) {
            $storage = app(MaterialStorage::class);
            foreach ($this->target->table('miti_materials')->whereNotNull('legacy_id')->get(['id', 'disk', 'storage_path']) as $material) {
                $exists = $storage->exists($material->disk, $material->storage_path);
                $this->count('material_files', $exists ? 'available' : 'missing');
                if (! $exists) {
                    $this->log(sprintf('  material #%d: file missing in storage (%s)', $material->id, $material->storage_path));
                }
            }
        }
    }

    private function importFirstSteps(Connection $legacy): void
    {
        $videos = $this->idMap('miti_videos');
        $rows = $legacy->select('SELECT * FROM first_steps ORDER BY id');
        $this->upsert('first_steps', 'miti_first_steps', $rows, function (object $row) use ($videos): ?array {
            $language = $this->language((int) $row->language_id);
            if ($language === null) {
                return null;
            }

            return [
                'language' => $language,
                'video_id' => $videos[(int) $row->video_id] ?? null,
                'title' => (string) $row->title,
                'description' => $row->description,
                'sort_order' => (int) $row->sort_order,
                'is_active' => (bool) $row->is_active,
                'created_at' => $this->unix($row->created_at),
                'updated_at' => $this->unix($row->updated_at),
                'deleted_at' => $this->unix($row->deleted_at),
            ];
        });
    }

    private function importNews(Connection $legacy): void
    {
        $sanitizer = app(RichTextSanitizer::class);
        $rows = $legacy->select('SELECT * FROM news ORDER BY id');
        $this->upsert('news', 'miti_news', $rows, function (object $row) use ($sanitizer): ?array {
            $language = $this->language((int) $row->language_id);
            if ($language === null) {
                return null;
            }

            return [
                'language' => $language,
                'author_id' => $this->user('UZ', $row->author_id),
                'title' => (string) $row->title,
                'content' => $sanitizer->clean($this->rewriteAssetUrls((string) $row->content)),
                'preview_path' => $this->copyAsset($row->preview),
                'is_active' => (bool) $row->is_active,
                'created_at' => $this->unix($row->created_at),
                'updated_at' => $this->unix($row->updated_at),
                'deleted_at' => $this->unix($row->deleted_at),
            ];
        });
    }

    private function importEvents(Connection $legacy): void
    {
        $rows = $legacy->select('SELECT * FROM events ORDER BY id');
        $this->upsert('events', 'miti_events', $rows, function (object $row): ?array {
            $language = $this->language((int) $row->language_id);
            if ($language === null || ! in_array($row->event_type, ['online', 'offline'], true)) {
                return null;
            }

            return [
                'language' => $language,
                'author_id' => $this->user('UZ', $row->author_id),
                'title' => (string) $row->title,
                'event_type' => $row->event_type,
                'starts_at' => $this->unix($row->event_at),
                'join_url' => $row->join_url ?: null,
                'is_active' => (bool) $row->is_active,
                'created_at' => $this->unix($row->created_at),
                'updated_at' => $this->unix($row->updated_at),
                'deleted_at' => $this->unix($row->deleted_at),
            ];
        });
    }

    /** The KZ database holds an hourly copy of the UZ content with the same ids; report any drift. */
    private function compareMarketCopies(Connection $content): void
    {
        foreach ($this->sources() as $market => $connection) {
            if ($connection === $content->getName()) {
                continue;
            }
            $copy = $this->legacy($connection);
            foreach (['video_categories' => 'id', 'videos' => 'bunny_video_id', 'material_categories' => 'id', 'materials' => 'storage_path'] as $table => $key) {
                $master = collect($content->select("SELECT id, {$key} AS k FROM {$table}"))->pluck('k', 'id');
                $mirror = collect($copy->select("SELECT id, {$key} AS k FROM {$table}"))->pluck('k', 'id');
                $drift = $mirror->filter(fn ($value, $id): bool => $master->get($id) !== $value)->count() + $master->diffKeys($mirror)->count();
                $this->report['market_copies'][$market.'.'.$table.'_drift'] = $drift;
                if ($drift > 0) {
                    $this->log(sprintf('WARNING: %s.%s differs from the content master in %d rows (content is read from the master only).', $market, $table, $drift));
                }
            }
        }
    }

    /** Copies preview images of imported rows that have none yet (re-runnable once the files are reachable). */
    private function importAssets(Connection $legacy): void
    {
        foreach (['video_categories' => 'miti_video_categories', 'videos' => 'miti_videos'] as $source => $table) {
            $previews = collect($legacy->select("SELECT id, preview_url FROM {$source} WHERE preview_url IS NOT NULL AND preview_url <> ''"))->pluck('preview_url', 'id');
            $this->target->table($table)->whereNotNull('legacy_id')->whereNull('preview_path')->orderBy('id')
                ->each(function (object $row) use ($previews, $table): void {
                    $url = $previews->get($row->legacy_id);
                    if ($url === null) {
                        return;
                    }
                    $path = $this->copyAsset($url);
                    $this->count($table.'_previews', $path === null ? 'missing' : 'copied');
                    if ($path !== null) {
                        $this->target->table($table)->where('id', $row->id)->update(['preview_path' => $path]);
                    }
                });
        }
    }

    private function importProgress(Connection $legacy, string $market): void
    {
        $videos = $this->idMap('miti_videos');
        $users = $this->userMap($market);
        $key = $market.'.progress';
        $this->report[$key] = ['source' => 0, 'merged' => 0, 'skipped_user' => 0, 'skipped_video' => 0];
        $missingUsers = [];

        $legacy->table('user_video_progress')->orderBy('user_id')->orderBy('video_id')->chunk(self::CHUNK, function ($rows) use ($videos, $users, $key, &$missingUsers): void {
            $values = [];
            foreach ($rows as $row) {
                $this->report[$key]['source']++;
                $userId = $users[(int) $row->user_id] ?? null;
                $videoId = $videos[(int) $row->video_id] ?? null;
                if ($userId === null) {
                    $this->report[$key]['skipped_user']++;
                    $missingUsers[(int) $row->user_id] = true;

                    continue;
                }
                if ($videoId === null) {
                    $this->report[$key]['skipped_video']++;

                    continue;
                }
                $updated = $this->time($row->updated_at) ?? now()->toImmutable();
                $completed = (bool) $row->completed;
                $values[] = [$userId, $videoId, max(0, (int) $row->watched_seconds), $completed,
                    $completed ? ($this->time($row->completed_at) ?? $updated) : null, $updated, $updated, $updated];
            }
            if ($values === []) {
                return;
            }
            $this->transaction(function () use ($values): void {
                $placeholders = implode(', ', array_fill(0, count($values), '(?, ?, ?, ?, ?, ?, ?, ?)'));
                $this->target->statement(<<<SQL
                    INSERT INTO miti_video_progress (user_id, video_id, watched_seconds, completed, completed_at, last_played_at, created_at, updated_at)
                    VALUES {$placeholders}
                    ON CONFLICT (user_id, video_id) DO UPDATE SET
                        watched_seconds = GREATEST(miti_video_progress.watched_seconds, EXCLUDED.watched_seconds),
                        completed = miti_video_progress.completed OR EXCLUDED.completed,
                        completed_at = LEAST(miti_video_progress.completed_at, EXCLUDED.completed_at),
                        last_played_at = GREATEST(miti_video_progress.last_played_at, EXCLUDED.last_played_at),
                        updated_at = GREATEST(miti_video_progress.updated_at, EXCLUDED.updated_at)
                    SQL, array_merge(...$values));
            });
            $this->report[$key]['merged'] += count($values);
        });

        $this->log(sprintf('[%s] progress: %d rows, %d merged, %d without a mapped user, %d without an imported video.', $market,
            $this->report[$key]['source'], $this->report[$key]['merged'], $this->report[$key]['skipped_user'], $this->report[$key]['skipped_video']));
        if ($missingUsers !== []) {
            $this->log(sprintf('  [%s] unmapped legacy user ids: %s', $market, implode(', ', array_slice(array_keys($missingUsers), 0, 50))));
        }
    }

    private function importOverrides(Connection $legacy, string $market): void
    {
        if (! $legacy->getSchemaBuilder()->hasColumn('users', 'rank_override')) {
            return;
        }
        $users = $this->userMap($market);
        foreach ($legacy->select('SELECT id, rank_override FROM users WHERE rank_override IS NOT NULL') as $row) {
            $userId = $users[(int) $row->id] ?? null;
            if ($userId === null) {
                $this->count($market.'.overrides', 'skipped_user');

                continue;
            }
            $query = $this->target->table('users')->where('id', $userId);
            if (! $this->updateExisting) {
                $query->whereNull('miti_rank_override');
            }
            $updated = $query->update(['miti_rank_override' => max(-1, min(9, (int) $row->rank_override))]);
            $this->count($market.'.overrides', $updated > 0 ? 'applied' : 'kept_existing');
        }
    }

    private function importSubscribers(Connection $legacy, string $market): void
    {
        if (! $legacy->getSchemaBuilder()->hasTable('miti_telegram_users')) {
            return;
        }
        $linked = $this->target->table('users')->whereNotNull('telegram_user_id')->pluck('id', 'telegram_user_id');
        $legacy->table('miti_telegram_users')->orderBy('id')->chunk(self::CHUNK, function ($rows) use ($market, $linked): void {
            $this->transaction(function () use ($rows, $market, $linked): void {
                foreach ($rows as $row) {
                    $this->count($market.'.subscribers', 'source');
                    $exists = $this->target->table('telegram_subscribers')->where('telegram_user_id', $row->telegram_user_id)
                        ->orWhere('chat_id', $row->chat_id)->exists();
                    if ($exists) {
                        $this->count($market.'.subscribers', 'kept_existing');

                        continue;
                    }
                    $this->target->table('telegram_subscribers')->insert([
                        'telegram_user_id' => (int) $row->telegram_user_id,
                        'chat_id' => (int) $row->chat_id,
                        'user_id' => $linked[(int) $row->telegram_user_id] ?? null,
                        'username' => $row->username ?: null,
                        'first_name' => $row->first_name ?: null,
                        'last_name' => $row->last_name ?: null,
                        'language_code' => $row->language_code ? mb_substr((string) $row->language_code, 0, 16) : null,
                        // They started the retired MITI bot; the unified bot learns on the first send whether it can reach them.
                        'source' => 'legacy_miti',
                        'is_active' => (bool) $row->is_active && $row->blocked_at === null,
                        'started_at' => $this->time($row->started_at),
                        'last_started_at' => $this->time($row->last_started_at),
                        'blocked_at' => $this->time($row->blocked_at),
                        'created_at' => $this->time($row->created_at) ?? now(),
                        'updated_at' => now(),
                    ]);
                    $this->count($market.'.subscribers', 'imported');
                }
            });
        });
    }

    private function importBroadcasts(Connection $legacy, string $market): void
    {
        if (! $legacy->getSchemaBuilder()->hasTable('miti_broadcasts')) {
            return;
        }
        // Both markets number their broadcasts from 1; KZ ids are offset to keep legacy_id unique.
        $offset = $market === 'UZ' ? 0 : 1_000_000_000;
        $this->upsert($market.'.broadcasts', 'miti_broadcasts', $legacy->select('SELECT * FROM miti_broadcasts ORDER BY id'), fn (object $row): array => [
            'text' => $row->text,
            // The legacy files lived on the Go server's disk and are not carried over.
            'file_name' => $row->file_name,
            'file_mime' => $row->file_mime,
            'file_size' => $row->file_size,
            'file_kind' => $row->file_kind,
            'telegram_file_id' => null,
            // Unfinished legacy broadcasts are not resumed: their files and recipients stayed with the old bot.
            'status' => $row->status === 'completed' ? 'completed' : 'failed',
            'total_recipients' => (int) $row->total_recipients,
            'sent_count' => (int) $row->sent_count,
            'failed_count' => (int) $row->failed_count,
            'last_error' => $row->last_error,
            'created_by' => $this->user($market, $row->created_by),
            'started_at' => $this->time($row->started_at),
            'completed_at' => $this->time($row->completed_at),
            'created_at' => $this->time($row->created_at),
            'updated_at' => $this->time($row->updated_at),
        ], $offset);
    }

    /**
     * Opt-in: legacy users.id_telegram was attached after the auth bot checked
     * the shared contact against the account phone. Only ids owned by exactly
     * one legacy account (across both markets) are linked, and never over an
     * existing link.
     */
    private function importTelegramLinks(): void
    {
        $owners = [];
        foreach ($this->sources() as $market => $connection) {
            foreach ($this->legacy($connection)->select("SELECT id, id_telegram FROM users WHERE id_telegram IS NOT NULL AND id_telegram <> ''") as $row) {
                if (preg_match('/^[1-9][0-9]{3,15}$/', trim((string) $row->id_telegram)) === 1) {
                    $owners[(int) $row->id_telegram][] = [$market, (int) $row->id];
                }
            }
        }
        foreach ($owners as $telegramId => $accounts) {
            if (count($accounts) !== 1) {
                $this->count('telegram_links', 'ambiguous');

                continue;
            }
            [$market, $legacyId] = $accounts[0];
            $userId = $this->userMap($market)[$legacyId] ?? null;
            if ($userId === null) {
                $this->count('telegram_links', 'skipped_user');

                continue;
            }
            if ($this->target->table('users')->where('telegram_user_id', $telegramId)->exists()) {
                $this->count('telegram_links', 'taken');

                continue;
            }
            $updated = $this->target->table('users')->where('id', $userId)->whereNull('telegram_user_id')->update(['telegram_user_id' => $telegramId]);
            $this->count('telegram_links', $updated > 0 ? 'linked' : 'kept_existing');
        }
    }

    /** Source vs destination counts and integrity checks, written to the report. */
    private function verify(): void
    {
        $content = $this->legacy((string) config('miti.legacy.content_connection'));
        $checks = [];
        if ($this->enabled('content')) {
            foreach (['video_categories' => 'miti_video_categories', 'videos' => 'miti_videos', 'material_categories' => 'miti_material_categories',
                'materials' => 'miti_materials', 'first_steps' => 'miti_first_steps', 'news' => 'miti_news', 'events' => 'miti_events'] as $source => $table) {
                $sourceCount = (int) $content->table($source)->count();
                $query = $this->target->table($table)->whereNotNull('legacy_id');
                $targetCount = (int) $query->count();
                $checks[$table] = ['source' => $sourceCount, 'target' => $targetCount, 'skipped' => (int) ($this->report[$source]['skipped'] ?? 0)];
            }
            $checks['video_translation_groups'] = [
                'source' => (int) $content->table('videos')->distinct()->count($content->raw('COALESCE(translation_group_id, id)')),
                'target' => (int) $this->target->table('miti_videos')->whereNotNull('legacy_id')->distinct()->count('translation_group'),
            ];
            $checks['videos_in_foreign_language_group'] = ['target' => (int) $this->target->selectOne(<<<'SQL'
                SELECT count(*) AS total FROM (
                    SELECT v.translation_group FROM miti_videos v JOIN miti_video_categories c ON c.id = v.category_id
                    WHERE v.deleted_at IS NULL GROUP BY v.translation_group HAVING count(*) > count(DISTINCT c.language)
                ) duplicates
                SQL)->total];
        }
        if ($this->enabled('progress')) {
            $checks['progress_rows'] = ['target' => (int) $this->target->table('miti_video_progress')->count()];
            $checks['progress_orphans'] = ['target' => (int) $this->target->table('miti_video_progress as p')
                ->leftJoin('users as u', 'u.id', '=', 'p.user_id')->leftJoin('miti_videos as v', 'v.id', '=', 'p.video_id')
                ->where(fn ($query) => $query->whereNull('u.id')->orWhereNull('v.id'))->count()];
        }
        $this->report['verification'] = collect($checks)->map(fn (array $check): array => array_map('intval', $check))->all();
        foreach ($checks as $name => $check) {
            $this->log(sprintf('  verify %-34s %s', $name, json_encode($check)));
        }
    }

    /**
     * Inserts rows missing in $table by legacy_id (or refreshes them with --update-existing).
     *
     * @param  array<int, object>  $rows
     * @param  Closure(object): ?array<string, mixed>  $map
     */
    private function upsert(string $name, string $table, array $rows, Closure $map, int $legacyOffset = 0): void
    {
        $this->report[$name] = ['source' => count($rows), 'inserted' => 0, 'updated' => 0, 'kept_existing' => 0, 'skipped' => 0];
        $existing = $this->target->table($table)->whereNotNull('legacy_id')->pluck('id', 'legacy_id');

        foreach (array_chunk($rows, self::CHUNK) as $chunk) {
            $this->transaction(function () use ($chunk, $map, $table, $name, $existing, $legacyOffset): void {
                foreach ($chunk as $row) {
                    $legacyId = (int) $row->id + $legacyOffset;
                    if ($existing->has($legacyId) && ! $this->updateExisting) {
                        $this->report[$name]['kept_existing']++;

                        continue;
                    }
                    $values = $map($row);
                    if ($values === null) {
                        $this->report[$name]['skipped']++;
                        $this->log(sprintf('  %s #%d skipped (unsupported language, section or missing parent)', $name, $row->id));

                        continue;
                    }
                    if ($existing->has($legacyId)) {
                        unset($values['translation_group'], $values['preview_path']);
                        $this->target->table($table)->where('legacy_id', $legacyId)->update($values);
                        $this->report[$name]['updated']++;
                    } else {
                        $values['created_at'] ??= now();
                        $values['updated_at'] ??= now();
                        $this->target->table($table)->insert([...$values, 'legacy_id' => $legacyId]);
                        $this->report[$name]['inserted']++;
                    }
                }
            });
        }
        $this->log(sprintf('%s: %s', $name, json_encode($this->report[$name])));
    }

    /** @return array<int, int> legacy id => id */
    private function idMap(string $table): array
    {
        return $this->target->table($table)->whereNotNull('legacy_id')->pluck('id', 'legacy_id')->map(fn ($id): int => (int) $id)->all();
    }

    /** @return array<int, int> */
    private function userMap(string $market): array
    {
        return $this->userMaps[$market] ??= $this->target->table('legacy_user_mappings')->where('market', $market)
            ->pluck('user_id', 'legacy_user_id')->map(fn ($id): int => (int) $id)->all();
    }

    private function user(string $market, mixed $legacyId): ?int
    {
        return $legacyId === null ? null : ($this->userMap($market)[(int) $legacyId] ?? null);
    }

    private function language(int $legacyId): ?string
    {
        $code = $this->languages[$legacyId] ?? null;

        return $code !== null && in_array($code, config('miti.languages'), true) ? $code : null;
    }

    /** The same legacy group always maps to the same uuid, so re-runs keep links intact. */
    private function group(string $kind, mixed $legacyGroupId): string
    {
        return Uuid::uuid5(self::UUID_NAMESPACE, $kind.':'.(int) $legacyGroupId)->toString();
    }

    private function time(mixed $value): ?CarbonImmutable
    {
        if ($value === null || $value === '' || str_starts_with((string) $value, '0000-00-00')) {
            return null;
        }

        return CarbonImmutable::parse((string) $value, (string) config('miti.legacy.timezone'))->utc();
    }

    private function unix(mixed $value): ?CarbonImmutable
    {
        return $value === null || (int) $value <= 0 ? null : CarbonImmutable::createFromTimestampUTC((int) $value);
    }

    /**
     * Copies a legacy dashboard upload (/sys/upfile/...) to the public disk.
     * Returns the stored path, or null when the file cannot be found.
     */
    private function copyAsset(mixed $url): ?string
    {
        if (! is_string($url) || ! str_starts_with($url, '/sys/upfile/')) {
            return null;
        }
        $relative = substr($url, strlen('/sys/upfile/'));
        if (str_contains($relative, '..')) {
            return null;
        }
        $target = 'miti/legacy/'.$relative;
        if (Storage::disk('public')->exists($target)) {
            return $target;
        }
        if ($this->dryRun) {
            return $this->assetReachable($url) ? $target : null;
        }

        $local = $this->assetsPath === null ? null : rtrim($this->assetsPath, '/').$url;
        if ($local !== null && File::isFile($local)) {
            Storage::disk('public')->put($target, File::get($local));

            return $target;
        }
        if ($this->assetsBaseUrl !== null) {
            try {
                $response = Http::connectTimeout(5)->timeout(60)->get(rtrim($this->assetsBaseUrl, '/').$url);
                if ($response->successful() && str_starts_with((string) $response->header('Content-Type'), 'image/')) {
                    Storage::disk('public')->put($target, $response->body());

                    return $target;
                }
            } catch (Throwable) {
                // Reported as missing below.
            }
        }
        $this->log('  asset not found: '.$url);

        return null;
    }

    private function assetReachable(string $url): bool
    {
        return $this->assetsPath !== null && File::isFile(rtrim($this->assetsPath, '/').$url);
    }

    private function rewriteAssetUrls(string $html): string
    {
        return (string) preg_replace_callback('#(["\'])(/sys/upfile/[^"\']+)\1#', function (array $match): string {
            $path = $this->copyAsset($match[2]);

            return $match[1].($path === null ? $match[2] : Storage::disk('public')->url($path)).$match[1];
        }, $html);
    }

    /** @return array<string, string> market => connection */
    private function sources(): array
    {
        return ['UZ' => 'legacy_uz', 'KZ' => 'legacy_kz'];
    }

    private function legacy(string $connection): Connection
    {
        $legacy = DB::connection($connection);
        if ($legacy->getDriverName() === 'pgsql' || $connection === $this->target->getName()) {
            throw new RuntimeException("Connection {$connection} is not a legacy database.");
        }

        return $legacy;
    }

    private function enabled(string $step): bool
    {
        return in_array($step, $this->steps, true);
    }

    private function transaction(Closure $callback): void
    {
        // A dry run already holds one outer transaction that is rolled back.
        $this->dryRun ? $callback() : $this->target->transaction($callback);
    }

    private function count(string $section, string $key): void
    {
        $this->report[$section][$key] = ($this->report[$section][$key] ?? 0) + 1;
    }

    private function log(string $message): void
    {
        ($this->logger)($message);
    }
}
