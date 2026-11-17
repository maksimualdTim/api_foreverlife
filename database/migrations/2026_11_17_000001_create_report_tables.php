<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Admin reports: legacy order history, travel and car (auto) bonuses earned
 * by rank, and legacy analytics that have no counterpart in the new ledger.
 */
return new class extends Migration
{
    public function up(): void
    {
        /*
         * Legacy package purchases and upgrades become order history. They
         * belong to no activity period and grant no PV.
         */
        Schema::table('orders', function (Blueprint $table): void {
            $table->char('legacy_market', 2)->nullable();
            $table->unsignedBigInteger('legacy_id')->nullable();
            $table->unique(['legacy_market', 'legacy_id']);
        });
        DB::statement('ALTER TABLE orders ALTER COLUMN activity_period_id DROP NOT NULL');
        DB::statement('ALTER TABLE orders ALTER COLUMN region_id DROP NOT NULL');
        DB::statement('CREATE INDEX orders_legacy_user_idx ON orders (user_id) WHERE legacy_id IS NOT NULL');
        DB::statement('ALTER TABLE orders ADD CONSTRAINT orders_legacy_check CHECK ((legacy_market IS NULL) = (legacy_id IS NULL) AND (legacy_id IS NOT NULL OR (activity_period_id IS NOT NULL AND region_id IS NOT NULL)))');

        Schema::create('rank_rewards', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('type', 8);
            $table->smallInteger('rank');
            $table->unsignedSmallInteger('slot')->default(1);
            $table->decimal('amount', 12, 2);
            $table->timestampTz('awarded_at');
            $table->boolean('is_traveled')->default(false);
            $table->timestampTz('traveled_at')->nullable();
            $table->char('legacy_market', 2)->nullable();
            $table->unsignedBigInteger('legacy_id')->nullable();
            $table->timestampsTz();
            $table->unique(['user_id', 'type', 'rank', 'slot']);
            $table->unique(['legacy_market', 'legacy_id']);
            $table->index(['type', 'awarded_at']);
        });
        DB::statement("ALTER TABLE rank_rewards ADD CONSTRAINT rank_rewards_values_check CHECK (type IN ('travel','auto') AND rank BETWEEN 0 AND 9 AND slot > 0 AND amount >= 0)");

        Schema::create('legacy_report_entries', function (Blueprint $table): void {
            $table->id();
            $table->char('market', 2);
            $table->string('source', 16);
            $table->unsignedBigInteger('legacy_id');
            $table->string('kind', 16);
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('counterparty_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->decimal('amount', 18, 2);
            $table->boolean('is_paid')->default(true);
            $table->string('title')->nullable();
            $table->text('description')->nullable();
            $table->timestampTz('occurred_at');
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['market', 'source', 'legacy_id']);
            $table->index(['kind', 'occurred_at']);
            $table->index(['user_id', 'kind']);
        });
        DB::statement("ALTER TABLE legacy_report_entries ADD CONSTRAINT legacy_report_entries_kind_check CHECK (kind IN ('invite','step','card_topup','turnover') AND market IN ('UZ','KZ'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('legacy_report_entries');
        Schema::dropIfExists('rank_rewards');
        DB::statement('DELETE FROM order_items WHERE order_id IN (SELECT id FROM orders WHERE legacy_id IS NOT NULL)');
        DB::statement('DELETE FROM orders WHERE legacy_id IS NOT NULL');
        DB::statement('ALTER TABLE orders DROP CONSTRAINT orders_legacy_check');
        DB::statement('DROP INDEX orders_legacy_user_idx');
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropUnique(['legacy_market', 'legacy_id']);
            $table->dropColumn(['legacy_market', 'legacy_id']);
        });
        DB::statement('ALTER TABLE orders ALTER COLUMN region_id SET NOT NULL');
        DB::statement('ALTER TABLE orders ALTER COLUMN activity_period_id SET NOT NULL');
    }
};
