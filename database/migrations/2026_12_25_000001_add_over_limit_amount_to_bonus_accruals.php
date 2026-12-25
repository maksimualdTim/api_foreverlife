<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The part of a step or Hamkor accrual over the payout limit of the partner's package: it is recorded but never paid.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bonus_accruals', function (Blueprint $table): void {
            $table->decimal('over_limit_amount', 20, 2)->default(0);
        });
        DB::statement('ALTER TABLE bonus_accruals ADD CONSTRAINT bonus_accruals_over_limit_check CHECK (over_limit_amount BETWEEN 0 AND amount)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE bonus_accruals DROP CONSTRAINT bonus_accruals_over_limit_check');
        Schema::table('bonus_accruals', function (Blueprint $table): void {
            $table->dropColumn('over_limit_amount');
        });
    }
};
