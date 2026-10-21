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
        Schema::create('ledger_accounts', function (Blueprint $table) {
            $table->bigIncrements('id');

            $table->foreignId('user_id')
                ->nullable()
                ->constrained('users')
                ->restrictOnDelete();

            // Для системных счетов:
            // system_treasury
            // bonus_pool
            // legacy_clearing
            $table->string('code', 64)->nullable();

            $table->string('type', 16); // user | system

            // Пока можно BALANCE.
            // Если реально несколько валют/единиц — UZS, USD, POINT и т.п.
            $table->string('asset_code', 16)->default('BALANCE');

            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['user_id', 'asset_code']);
            $table->unique(['code', 'asset_code']);
        });

        DB::statement("
            ALTER TABLE ledger_accounts
            ADD CONSTRAINT ledger_accounts_owner_check
            CHECK (
                (
                    type = 'user'
                    AND user_id IS NOT NULL
                    AND code IS NULL
                )
                OR
                (
                    type = 'system'
                    AND user_id IS NULL
                    AND code IS NOT NULL
                )
            )
        ");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ledger_accounts');
    }
};
