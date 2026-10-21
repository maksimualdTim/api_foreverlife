<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_period_activities', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('activity_period_id')->constrained()->restrictOnDelete();
            $table->boolean('is_active')->default(false);
            $table->char('program', 1)->default('A');
            $table->timestampTz('expires_at')->nullable();
            foreach (['personal_pv', 'personal_pv_without_upgrade', 'left_pv', 'right_pv', 'left_pv_without_upgrade', 'right_pv_without_upgrade', 'cashback', 'invite', 'binary'] as $column) {
                $table->decimal($column, 20, 2)->default(0);
            }
            $table->timestampTz('recalculated_at')->nullable();
            $table->unique(['user_id', 'activity_period_id']);
        });
        Schema::create('volume_contributions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('activity_period_id')->constrained()->restrictOnDelete();
            $table->foreignId('purchaser_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('ancestor_id')->constrained('users')->restrictOnDelete();
            $table->string('side', 5);
            $table->decimal('with_upgrade', 20, 2);
            $table->decimal('without_upgrade', 20, 2);
            $table->unique(['activity_period_id', 'purchaser_id', 'ancestor_id']);
            $table->index(['activity_period_id', 'ancestor_id', 'side']);
        });
        Schema::create('rank_volume_baselines', function (Blueprint $table): void {
            $table->foreignId('user_id')->primary()->constrained()->restrictOnDelete();
            foreach (['left_volume_with_upgrade', 'right_volume_with_upgrade', 'left_volume_without_upgrade', 'right_volume_without_upgrade'] as $column) {
                $table->decimal($column, 20, 2)->default(0);
            }
            $table->timestampTz('captured_at');
        });
        DB::statement('INSERT INTO rank_volume_baselines (user_id, left_volume_with_upgrade, right_volume_with_upgrade, left_volume_without_upgrade, right_volume_without_upgrade, captured_at) SELECT user_id, left_volume_with_upgrade, right_volume_with_upgrade, left_volume_without_upgrade, right_volume_without_upgrade, NOW() FROM binary_tree_volumes');
        Schema::create('bonus_settlements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('activity_period_id')->unique()->constrained()->restrictOnDelete();
            $table->timestampTz('started_at');
            $table->timestampTz('calculated_at')->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->jsonb('totals')->nullable();
            $table->text('last_error')->nullable();
        });
        Schema::create('bonus_payouts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('activity_period_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('type', 16);
            $table->decimal('amount', 20, 2);
            $table->foreignId('ledger_transaction_id')->unique()->constrained()->restrictOnDelete();
            $table->jsonb('calculation');
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['activity_period_id', 'user_id', 'type']);
        });
        Schema::create('outbox_events', function (Blueprint $table): void {
            $table->id();
            $table->string('event_key', 160)->unique();
            $table->string('type', 40);
            $table->jsonb('payload');
            $table->unsignedInteger('attempts')->default(0);
            $table->timestampTz('available_at');
            $table->timestampTz('processed_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestampsTz();
            $table->index(['processed_at', 'available_at', 'id']);
        });
        DB::statement("ALTER TABLE volume_contributions ADD CONSTRAINT contribution_values_check CHECK (side IN ('left','right') AND with_upgrade >= without_upgrade AND without_upgrade >= 0 AND purchaser_id <> ancestor_id)");
        DB::statement("ALTER TABLE bonus_payouts ADD CONSTRAINT payouts_values_check CHECK (amount > 0 AND type IN ('cashback','invite','binary'))");
    }

    public function down(): void
    {
        foreach (['outbox_events', 'bonus_payouts', 'bonus_settlements', 'rank_volume_baselines', 'volume_contributions', 'user_period_activities'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
