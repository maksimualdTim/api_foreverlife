<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('pgsql')->table('binary_tree_volumes', function (Blueprint $table): void {
            $table->decimal('left_paid_volume_without_upgrade', 24, 6)->default(0);
            $table->decimal('right_paid_volume_without_upgrade', 24, 6)->default(0);
        });

        // Old imports stored users.chap_w in consumed_volume_without_upgrade.
        // Existing live rows can be backfilled for the LEFT side only.
        // Re-import is required to recover ong_w for the RIGHT side.
        DB::connection('pgsql')->statement(<<<'SQL'
            UPDATE binary_tree_volumes
            SET left_paid_volume_without_upgrade = consumed_volume_without_upgrade
            SQL);
    }

    public function down(): void
    {
        Schema::connection('pgsql')->table('binary_tree_volumes', function (Blueprint $table): void {
            $table->dropColumn([
                'left_paid_volume_without_upgrade',
                'right_paid_volume_without_upgrade',
            ]);
        });
    }
};
