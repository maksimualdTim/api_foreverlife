<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('product_regions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->string('region', 2);
            $table->decimal('price', 14, 2)->default(0);
            $table->unsignedInteger('pv')->default(0);
            $table->unsignedInteger('stock')->default(0);
            $table->timestamps();
            $table->unique(['product_id', 'region']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE product_regions ADD CONSTRAINT product_regions_values_check CHECK (region IN ('kk', 'uz') AND price >= 0 AND pv >= 0 AND stock >= 0)");
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('product_regions');
    }
};
