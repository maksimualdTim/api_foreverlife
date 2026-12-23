<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Partners who bought Pro in the legacy system can upgrade by the rules an administrator opens to them. Their package has
 * no variant in the new catalog and was bought before the first activity period, so their entitlement has neither.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('package_upgrade_rules', function (Blueprint $table): void {
            $table->boolean('allows_legacy')->default(false);
        });
        Schema::table('package_entitlements', function (Blueprint $table): void {
            $table->foreignId('package_variant_id')->nullable()->change();
            $table->foreignId('start_period_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        DB::statement('DELETE FROM package_entitlements WHERE package_variant_id IS NULL OR start_period_id IS NULL');
        Schema::table('package_entitlements', function (Blueprint $table): void {
            $table->foreignId('package_variant_id')->nullable(false)->change();
            $table->foreignId('start_period_id')->nullable(false)->change();
        });
        Schema::table('package_upgrade_rules', function (Blueprint $table): void {
            $table->dropColumn('allows_legacy');
        });
    }
};
