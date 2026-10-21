<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(
            'notifications',
            function (Blueprint $table): void {
                $table->bigIncrements('id');

                $table->foreignId('user_id')
                    ->constrained('users')
                    ->cascadeOnDelete();

                $table->string(
                    'type',
                    64,
                );

                $table->string(
                    'title',
                    160,
                );

                $table->text('message');

                $table->jsonb('data')
                    ->nullable();

                $table->timestampTz(
                    'read_at',
                )->nullable();

                $table->timestampTz(
                    'created_at',
                )->useCurrent();

                $table->index([
                    'user_id',
                    'id',
                ]);

                $table->index([
                    'user_id',
                    'read_at',
                ]);
            },
        );
    }

    public function down(): void
    {
        Schema::dropIfExists(
            'notifications',
        );
    }
};
