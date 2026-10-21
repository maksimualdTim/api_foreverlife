<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_rank_history', function (Blueprint $table) {
            $table->id();

            $table->foreignId('user_id');

            $table->smallInteger('rank');

            $table->timestampTz('awarded_at');

            $table->timestampTz('created_at')->useCurrent();

            $table
                ->foreign(
                    'user_id',
                    'user_rank_history_user_fk',
                )
                ->references('id')
                ->on('users')
                ->cascadeOnDelete();

            $table->index(
                'rank',
                'user_rank_history_rank_idx',
            );
        });

        DB::statement(<<<'SQL'
            CREATE INDEX user_rank_history_user_awarded_idx
            ON user_rank_history (
                user_id,
                awarded_at DESC,
                id DESC
            )
        SQL);

        DB::statement(<<<'SQL'
            ALTER TABLE user_rank_history
            ADD CONSTRAINT user_rank_history_rank_check
            CHECK (
                rank BETWEEN -1 AND 9
            )
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('user_rank_history');
    }
};
