<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Hamkor bonus earned in the legacy system but not paid out before the import. The next accrual run pays it and is
 * recorded in bonus_settlement_id.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('legacy_hamkor_balances', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->char('market', 2);
            // `users`: the sponsor's users.wallet; `st`: a bonus for a referral who was not placed in the tree yet.
            $table->string('source', 8);
            $table->unsignedBigInteger('legacy_id');
            $table->decimal('amount', 20, 2);
            $table->foreignId('bonus_settlement_id')->nullable()->constrained()->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['market', 'source', 'legacy_id']);
            $table->index(['user_id', 'bonus_settlement_id']);
        });
        DB::statement("ALTER TABLE legacy_hamkor_balances ADD CONSTRAINT legacy_hamkor_balances_values_check CHECK (amount > 0 AND market IN ('UZ','KZ') AND source IN ('users','st'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('legacy_hamkor_balances');
    }
};
