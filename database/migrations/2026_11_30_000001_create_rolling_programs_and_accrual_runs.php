<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Programs now run from their own activation date instead of the fixed 8th-to-8th period, and bonuses are accrued
 * on a schedule (step and invite on the 1st, 8th, 16th and 24th; gift on the 8th) instead of once per period.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_programs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->char('program', 1);
            $table->timestampTz('activated_at');
            $table->timestampTz('expires_at');
            $table->foreignId('order_item_id')->nullable()->constrained()->restrictOnDelete();
            $table->timestampsTz();
            $table->index(['user_id', 'activated_at', 'expires_at']);
        });
        DB::statement("ALTER TABLE user_programs ADD CONSTRAINT user_programs_values_check CHECK (program IN ('A','B','C') AND expires_at > activated_at)");
        DB::statement(<<<'SQL'
            INSERT INTO user_programs (user_id, program, activated_at, expires_at, order_item_id, created_at, updated_at)
            SELECT user_id, program, created_at, expires_at, COALESCE(upgrade_item_id, order_item_id), NOW(), NOW()
            FROM package_entitlements WHERE program IN ('B', 'C') AND expires_at > created_at
            SQL);

        Schema::table('binary_tree_volumes', function (Blueprint $table): void {
            $table->decimal('step_left_volume', 20, 2)->default(0);
            $table->decimal('step_right_volume', 20, 2)->default(0);
            $table->decimal('step_paid_volume', 20, 2)->default(0);
        });
        // Existing users start from their legacy "without upgrade" volumes and the matched volume already paid out.
        DB::statement(<<<'SQL'
            UPDATE binary_tree_volumes SET step_left_volume = left_volume_without_upgrade, step_right_volume = right_volume_without_upgrade,
                step_paid_volume = LEAST(GREATEST(left_paid_volume_without_upgrade, right_paid_volume_without_upgrade), left_volume_without_upgrade, right_volume_without_upgrade)
            SQL);

        Schema::create('step_volume_credits', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('pv_event_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('side', 5);
            $table->decimal('amount', 20, 2);
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['pv_event_id', 'user_id']);
        });

        Schema::table('bonus_settlements', function (Blueprint $table): void {
            $table->dropUnique(['activity_period_id']);
            $table->timestampTz('run_at')->nullable();
        });
        DB::statement('UPDATE bonus_settlements SET run_at = activity_periods.ends_at FROM activity_periods WHERE activity_periods.id = bonus_settlements.activity_period_id');
        Schema::table('bonus_settlements', function (Blueprint $table): void {
            $table->timestampTz('run_at')->nullable(false)->unique()->change();
            $table->foreignId('activity_period_id')->nullable()->change();
            $table->index('activity_period_id');
        });

        Schema::table('bonus_payouts', function (Blueprint $table): void {
            $table->dropUnique(['activity_period_id', 'user_id', 'type']);
            $table->foreignId('bonus_settlement_id')->nullable()->constrained()->restrictOnDelete();
            $table->index(['activity_period_id', 'user_id']);
        });
        DB::statement('UPDATE bonus_payouts SET bonus_settlement_id = bonus_settlements.id FROM bonus_settlements WHERE bonus_settlements.activity_period_id = bonus_payouts.activity_period_id');
        Schema::table('bonus_payouts', function (Blueprint $table): void {
            $table->unique(['bonus_settlement_id', 'user_id', 'type']);
        });

        Schema::create('bonus_accruals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('bonus_settlement_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('type', 16);
            $table->decimal('amount', 20, 2);
            $table->foreignId('order_item_id')->nullable()->constrained()->restrictOnDelete();
            $table->jsonb('calculation');
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['bonus_settlement_id', 'user_id', 'type']);
        });
        DB::statement("ALTER TABLE bonus_accruals ADD CONSTRAINT bonus_accruals_values_check CHECK (amount > 0 AND type IN ('cashback','invite','binary'))");
        // A referral's first package earns their sponsor the invite bonus once.
        DB::statement("CREATE UNIQUE INDEX bonus_accruals_invite_item_unique ON bonus_accruals (order_item_id) WHERE type = 'invite'");
    }

    public function down(): void
    {
        Schema::dropIfExists('bonus_accruals');
        Schema::table('bonus_payouts', function (Blueprint $table): void {
            $table->dropUnique(['bonus_settlement_id', 'user_id', 'type']);
            $table->dropIndex(['activity_period_id', 'user_id']);
            $table->dropConstrainedForeignId('bonus_settlement_id');
            $table->unique(['activity_period_id', 'user_id', 'type']);
        });
        Schema::table('bonus_settlements', function (Blueprint $table): void {
            $table->dropIndex(['activity_period_id']);
            $table->dropUnique(['run_at']);
            $table->dropColumn('run_at');
            $table->unique('activity_period_id');
        });
        Schema::dropIfExists('step_volume_credits');
        Schema::table('binary_tree_volumes', function (Blueprint $table): void {
            $table->dropColumn(['step_left_volume', 'step_right_volume', 'step_paid_volume']);
        });
        Schema::dropIfExists('user_programs');
    }
};
