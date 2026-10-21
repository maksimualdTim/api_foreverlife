<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('binary_tree_nodes', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id')->primary();

            $table->unsignedBigInteger('parent_user_id')->nullable();

            $table->string('position', 5)->nullable();

            $table->timestampTz('placed_at')->useCurrent();

            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table
                ->foreign(
                    'user_id',
                    'binary_tree_nodes_user_fk',
                )
                ->references('id')
                ->on('users')
                ->restrictOnDelete();

            $table->unique(
                [
                    'parent_user_id',
                    'position',
                ],
                'binary_tree_nodes_parent_position_unique',
            );

            $table->index(
                'parent_user_id',
                'binary_tree_nodes_parent_idx',
            );
        });

        /*
         * PostgreSQL-specific because we explicitly want
         * a deferrable self-reference.
         */
        DB::statement(<<<'SQL'
            ALTER TABLE binary_tree_nodes
            ADD CONSTRAINT binary_tree_nodes_parent_fk
            FOREIGN KEY (parent_user_id)
            REFERENCES binary_tree_nodes(user_id)
            ON DELETE RESTRICT
            DEFERRABLE INITIALLY IMMEDIATE
        SQL);

        DB::statement(<<<'SQL'
            ALTER TABLE binary_tree_nodes
            ADD CONSTRAINT binary_tree_nodes_not_self_parent
            CHECK (
                parent_user_id IS NULL
                OR parent_user_id <> user_id
            )
        SQL);

        DB::statement(<<<'SQL'
            ALTER TABLE binary_tree_nodes
            ADD CONSTRAINT binary_tree_nodes_position_check
            CHECK (
                (
                    parent_user_id IS NULL
                    AND position IS NULL
                )
                OR
                (
                    parent_user_id IS NOT NULL
                    AND position IN ('left', 'right')
                )
            )
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('binary_tree_nodes');
    }
};
