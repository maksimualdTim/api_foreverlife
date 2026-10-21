<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('binary_tree_volumes', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id')->primary();

            $table
                ->decimal(
                    'left_volume_without_upgrade',
                    18,
                    2,
                )
                ->default(0);

            $table
                ->decimal(
                    'right_volume_without_upgrade',
                    18,
                    2,
                )
                ->default(0);

            $table
                ->decimal(
                    'left_volume_with_upgrade',
                    18,
                    2,
                )
                ->default(0);

            $table
                ->decimal(
                    'right_volume_with_upgrade',
                    18,
                    2,
                )
                ->default(0);

            $table
                ->decimal(
                    'consumed_volume_without_upgrade',
                    18,
                    2,
                )
                ->default(0);

            $table->timestampTz('updated_at')->useCurrent();

            $table
                ->foreign(
                    'user_id',
                    'binary_tree_volumes_user_fk',
                )
                ->references('user_id')
                ->on('binary_tree_nodes')
                ->cascadeOnDelete();
        });

        DB::statement(<<<'SQL'
            ALTER TABLE binary_tree_volumes
            ADD CONSTRAINT binary_tree_volumes_non_negative_check
            CHECK (
                left_volume_without_upgrade >= 0
                AND right_volume_without_upgrade >= 0
                AND left_volume_with_upgrade >= 0
                AND right_volume_with_upgrade >= 0
                AND consumed_volume_without_upgrade >= 0
            )
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('binary_tree_volumes');
    }
};
