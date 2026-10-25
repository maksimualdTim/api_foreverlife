<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The MITI learning module (videos, media, materials, first steps, news and
 * events) and the subscribers of the unified Telegram bot. Additive only:
 * the single change to an existing table is the nullable users.miti_rank_override.
 *
 * Language versions of one piece of content share a translation_group uuid;
 * legacy_id keeps the imported row's id so the legacy importer is idempotent.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->smallInteger('miti_rank_override')->nullable();
        });
        DB::statement('ALTER TABLE users ADD CONSTRAINT users_miti_rank_override_check CHECK (miti_rank_override BETWEEN -1 AND 9)');

        Schema::create('miti_video_categories', function (Blueprint $table): void {
            $table->id();
            $table->string('section', 16);
            $table->string('language', 8);
            $table->uuid('translation_group');
            $table->string('title');
            $table->text('description')->nullable();
            $table->string('preview_path', 500)->nullable();
            $table->smallInteger('required_rank')->default(-1);
            $table->integer('sort_order')->default(0);
            $table->boolean('is_published')->default(false);
            $table->string('bunny_collection_id', 64)->nullable()->unique();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('legacy_id')->nullable()->unique();
            $table->timestamps();

            $table->unique(['translation_group', 'language']);
            $table->index(['section', 'language', 'is_published', 'sort_order']);
        });

        Schema::create('miti_videos', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('category_id')->constrained('miti_video_categories')->restrictOnDelete();
            $table->uuid('translation_group')->index();
            $table->string('bunny_video_id', 64)->unique();
            $table->string('title');
            $table->text('description')->nullable();
            $table->unsignedInteger('duration_seconds')->default(0);
            $table->integer('sort_order')->default(0);
            $table->string('status', 16)->default('created');
            $table->boolean('is_published')->default(false);
            $table->string('thumbnail_url', 1000)->nullable();
            $table->string('preview_path', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('legacy_id')->nullable()->unique();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['category_id', 'is_published', 'status', 'sort_order']);
        });

        Schema::create('miti_video_progress', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('video_id')->constrained('miti_videos')->cascadeOnDelete();
            $table->unsignedInteger('watched_seconds')->default(0);
            $table->boolean('completed')->default(false);
            $table->timestampTz('completed_at')->nullable();
            $table->timestampTz('last_played_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'video_id']);
            $table->index('video_id');
            $table->index(['user_id', 'completed', 'updated_at']);
        });

        Schema::create('miti_material_categories', function (Blueprint $table): void {
            $table->id();
            $table->string('language', 8);
            $table->uuid('translation_group');
            $table->string('title');
            $table->text('description')->nullable();
            $table->smallInteger('required_rank')->default(-1);
            $table->integer('sort_order')->default(0);
            $table->boolean('is_published')->default(false);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('legacy_id')->nullable()->unique();
            $table->timestamps();

            $table->unique(['translation_group', 'language']);
            $table->index(['language', 'is_published', 'sort_order']);
        });

        Schema::create('miti_materials', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('category_id')->constrained('miti_material_categories')->restrictOnDelete();
            $table->string('title');
            $table->text('description')->nullable();
            $table->string('original_filename');
            $table->string('disk', 32);
            $table->string('storage_path', 500);
            $table->string('file_extension', 20);
            $table->string('mime_type', 150);
            $table->unsignedBigInteger('file_size')->default(0);
            $table->integer('sort_order')->default(0);
            $table->boolean('is_published')->default(false);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedBigInteger('legacy_id')->nullable()->unique();
            $table->timestamps();

            $table->unique(['disk', 'storage_path']);
            $table->index(['category_id', 'is_published', 'sort_order']);
        });

        Schema::create('miti_first_steps', function (Blueprint $table): void {
            $table->id();
            $table->string('language', 8);
            $table->foreignId('video_id')->nullable()->constrained('miti_videos')->nullOnDelete();
            $table->string('title');
            $table->text('description')->nullable();
            $table->integer('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('legacy_id')->nullable()->unique();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['language', 'is_active', 'sort_order']);
        });

        Schema::create('miti_news', function (Blueprint $table): void {
            $table->id();
            $table->string('language', 8);
            $table->foreignId('author_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('title');
            $table->text('content');
            $table->string('preview_path', 500)->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('legacy_id')->nullable()->unique();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['language', 'is_active', 'created_at']);
        });

        Schema::create('miti_events', function (Blueprint $table): void {
            $table->id();
            $table->string('language', 8);
            $table->foreignId('author_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('title');
            $table->string('event_type', 16);
            $table->timestampTz('starts_at');
            $table->string('join_url', 1000)->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('legacy_id')->nullable()->unique();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['language', 'is_active', 'starts_at']);
        });

        Schema::create('telegram_subscribers', function (Blueprint $table): void {
            $table->id();
            $table->bigInteger('telegram_user_id')->unique();
            $table->bigInteger('chat_id')->unique();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('username')->nullable();
            $table->string('first_name')->nullable();
            $table->string('last_name')->nullable();
            $table->string('language_code', 16)->nullable();
            $table->string('source', 16)->default('bot');
            $table->boolean('is_active')->default(true);
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('last_started_at')->nullable();
            $table->timestampTz('blocked_at')->nullable();
            $table->unsignedBigInteger('legacy_id')->nullable()->unique();
            $table->timestamps();

            $table->index(['is_active', 'id']);
            $table->index('user_id');
        });

        Schema::create('miti_broadcasts', function (Blueprint $table): void {
            $table->id();
            $table->text('text')->nullable();
            $table->string('file_disk', 32)->nullable();
            $table->string('file_path', 1000)->nullable();
            $table->string('file_name')->nullable();
            $table->string('file_mime')->nullable();
            $table->unsignedBigInteger('file_size')->nullable();
            $table->string('file_kind', 16)->nullable();
            $table->string('telegram_file_id')->nullable();
            $table->string('status', 16)->default('queued');
            $table->unsignedInteger('total_recipients')->default(0);
            $table->unsignedInteger('sent_count')->default(0);
            $table->unsignedInteger('failed_count')->default(0);
            $table->unsignedInteger('blocked_count')->default(0);
            $table->text('last_error')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->unsignedBigInteger('legacy_id')->nullable()->unique();
            $table->timestamps();

            $table->index(['status', 'created_at']);
        });

        Schema::create('miti_broadcast_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('broadcast_id')->constrained('miti_broadcasts')->cascadeOnDelete();
            $table->foreignId('subscriber_id')->constrained('telegram_subscribers')->cascadeOnDelete();
            $table->string('status', 16)->default('pending');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->bigInteger('telegram_message_id')->nullable();
            $table->text('last_error')->nullable();
            $table->timestampTz('sent_at')->nullable();
            $table->timestamps();

            $table->unique(['broadcast_id', 'subscriber_id']);
            $table->index(['broadcast_id', 'status']);
        });

        Schema::create('miti_import_runs', function (Blueprint $table): void {
            $table->id();
            $table->boolean('dry_run');
            $table->string('status', 16);
            $table->json('options');
            $table->json('report')->nullable();
            $table->text('error')->nullable();
            $table->timestampTz('started_at');
            $table->timestampTz('finished_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('miti_import_runs');
        Schema::dropIfExists('miti_broadcast_deliveries');
        Schema::dropIfExists('miti_broadcasts');
        Schema::dropIfExists('telegram_subscribers');
        Schema::dropIfExists('miti_events');
        Schema::dropIfExists('miti_news');
        Schema::dropIfExists('miti_first_steps');
        Schema::dropIfExists('miti_materials');
        Schema::dropIfExists('miti_material_categories');
        Schema::dropIfExists('miti_video_progress');
        Schema::dropIfExists('miti_videos');
        Schema::dropIfExists('miti_video_categories');

        DB::statement('ALTER TABLE users DROP CONSTRAINT IF EXISTS users_miti_rank_override_check');
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('miti_rank_override');
        });
    }
};
