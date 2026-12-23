<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Product PV accepts two decimals, like package PV and the PV of orders. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_regions', function (Blueprint $table): void {
            $table->decimal('pv', 14, 2)->default(0)->change();
        });
    }

    public function down(): void
    {
        Schema::table('product_regions', function (Blueprint $table): void {
            $table->unsignedInteger('pv')->default(0)->change();
        });
    }
};
