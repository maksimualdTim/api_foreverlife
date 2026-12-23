<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The Uzbekistan and Kazakhstan networks have their own pool funds, and the matched step volume that inactive partners
 * lose on an accrual date is recorded.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Funds frozen before the split covered both networks and keep an empty market.
        Schema::table('pool_bonus_funds', function (Blueprint $table): void {
            $table->char('market', 2)->nullable();
            $table->dropUnique(['bonus_settlement_id', 'rank']);
            $table->unique(['bonus_settlement_id', 'market', 'rank']);
        });
        DB::statement("ALTER TABLE pool_bonus_funds ADD CONSTRAINT pool_bonus_funds_market_check CHECK (market IN ('UZ','KZ'))");
        Schema::create('step_volume_burns', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('bonus_settlement_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->decimal('left_volume', 20, 2);
            $table->decimal('right_volume', 20, 2);
            $table->decimal('paid_volume', 20, 2);
            $table->decimal('burned_volume', 20, 2);
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['bonus_settlement_id', 'user_id']);
            $table->index('user_id');
        });
        DB::statement('ALTER TABLE step_volume_burns ADD CONSTRAINT step_volume_burns_values_check CHECK (burned_volume > 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('step_volume_burns');
        DB::statement('ALTER TABLE pool_bonus_funds DROP CONSTRAINT pool_bonus_funds_market_check');
        DB::statement("DELETE FROM pool_bonus_funds WHERE market = 'KZ'");
        Schema::table('pool_bonus_funds', function (Blueprint $table): void {
            $table->dropUnique(['bonus_settlement_id', 'market', 'rank']);
            $table->unique(['bonus_settlement_id', 'rank']);
            $table->dropColumn('market');
        });
    }
};
