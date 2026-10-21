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
        Schema::table('payment_settings', function (Blueprint $table) {
            $table->boolean('office_maintenance_enabled')->default(false);
            $table->text('office_maintenance_message')->nullable();
        });

        DB::table('payment_settings')
            ->whereNull('office_maintenance_message')
            ->update([
                'office_maintenance_message' => 'Сайт временно на обслуживании. Идёт начисление бонусов. Пожалуйста, попробуйте позже.',
            ]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('payment_settings', function (Blueprint $table) {
            $table->dropColumn([
                'office_maintenance_enabled',
                'office_maintenance_message',
            ]);
        });
    }
};
