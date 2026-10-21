<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(
            'user_agreements',
            function (Blueprint $table): void {
                $table->bigIncrements('id');

                $table->foreignId('user_id')
                    ->constrained('users')
                    ->cascadeOnDelete();

                $table->string('type', 32);

                $table->string(
                    'version',
                    32,
                );

                $table->string(
                    'locale',
                    8,
                );

                $table->string(
                    'document_path',
                    255,
                );

                $table->timestampTz(
                    'accepted_at',
                );

                $table->string(
                    'ip_address',
                    45,
                )->nullable();

                $table->text(
                    'user_agent',
                )->nullable();

                $table->index([
                    'user_id',
                    'type',
                ]);
            },
        );
    }

    public function down(): void
    {
        Schema::dropIfExists(
            'user_agreements',
        );
    }
};
