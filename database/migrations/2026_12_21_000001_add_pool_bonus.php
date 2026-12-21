<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pool bonus: a monthly share of the company PV paid on the 8th to partners whose three largest
 * sponsorship (linear) branches reach a tier's volume. One row per tier and accrual run keeps the fund.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE bonus_payouts DROP CONSTRAINT payouts_values_check');
        DB::statement("ALTER TABLE bonus_payouts ADD CONSTRAINT payouts_values_check CHECK (amount > 0 AND type IN ('cashback','invite','binary','pool'))");
        DB::statement('ALTER TABLE bonus_accruals DROP CONSTRAINT bonus_accruals_values_check');
        DB::statement("ALTER TABLE bonus_accruals ADD CONSTRAINT bonus_accruals_values_check CHECK (amount > 0 AND type IN ('cashback','invite','binary','pool'))");
        Schema::create('pool_bonus_funds', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('bonus_settlement_id')->constrained()->restrictOnDelete();
            $table->foreignId('activity_period_id')->constrained()->restrictOnDelete();
            $table->smallInteger('rank');
            $table->decimal('minimum_branch_pv', 20, 2);
            $table->decimal('rate', 6, 2);
            $table->decimal('company_pv', 20, 2);
            $table->decimal('fund', 20, 2);
            $table->unsignedInteger('participants');
            $table->decimal('share', 20, 2);
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['bonus_settlement_id', 'rank']);
            $table->index(['activity_period_id', 'rank']);
        });
        DB::statement('ALTER TABLE pool_bonus_funds ADD CONSTRAINT pool_bonus_funds_values_check CHECK (rate > 0 AND company_pv >= 0 AND fund >= 0 AND share >= 0 AND (participants > 0 OR share = 0))');
    }

    public function down(): void
    {
        Schema::dropIfExists('pool_bonus_funds');
        DB::statement("DELETE FROM bonus_accruals WHERE type = 'pool'");
        DB::statement('ALTER TABLE bonus_accruals DROP CONSTRAINT bonus_accruals_values_check');
        DB::statement("ALTER TABLE bonus_accruals ADD CONSTRAINT bonus_accruals_values_check CHECK (amount > 0 AND type IN ('cashback','invite','binary'))");
        DB::statement('ALTER TABLE bonus_payouts DROP CONSTRAINT payouts_values_check');
        DB::statement("ALTER TABLE bonus_payouts ADD CONSTRAINT payouts_values_check CHECK (amount > 0 AND type IN ('cashback','invite','binary'))");
    }
};
