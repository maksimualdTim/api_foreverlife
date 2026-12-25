<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The expected pool bonus of the period, next to the other expected bonuses. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_period_activities', function (Blueprint $table): void {
            $table->decimal('pool', 20, 2)->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('user_period_activities', function (Blueprint $table): void {
            $table->dropColumn('pool');
        });
    }
};
