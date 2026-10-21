<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('legacy_user_mappings', function (Blueprint $table) {
            $table->id();

            $table->string('market', 2);

            $table->unsignedBigInteger('legacy_user_id');

            $table->unsignedBigInteger('legacy_key');

            $table->foreignId('user_id')
                ->constrained('users')
                ->restrictOnDelete();

            $table->timestampTz('created_at')->useCurrent();

            $table->unique([
                'market',
                'legacy_user_id',
            ]);

            $table->unique([
                'market',
                'legacy_key',
            ]);

            $table->index('user_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('legacy_user_mappings');
    }
};
