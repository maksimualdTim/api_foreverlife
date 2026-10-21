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
        Schema::create('ledger_transactions', function (Blueprint $table) {
            $table->bigIncrements('id');

            $table->ulid('public_id')->unique();

            $table->string('type', 32);
            // transfer
            // system_transfer
            // bonus
            // cashback
            // withdrawal
            // purchase
            // adjustment

            $table->string('subtype', 64)->nullable();

            // Например, если начисление сделал админ.
            // В UI всё равно можно отображать "Система".
            $table->foreignId('initiated_by_user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->text('description')->nullable();

            // Для связи с другими доменными объектами.
            $table->string('reference_type', 64)->nullable();
            $table->string('reference_id', 128)->nullable();
            $table->unique(
                [
                    'reference_type',
                    'reference_id',
                ],
                'ledger_transactions_reference_unique',
            );

            // Сторнирование.
            $table->foreignId('reversal_of_id')
                ->nullable()
                ->constrained('ledger_transactions')
                ->restrictOnDelete();

            $table->jsonb('metadata')->nullable();

            $table->timestampTz('occurred_at');
            $table->timestampTz('created_at')->useCurrent();

            $table->index(['occurred_at', 'id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ledger_transactions');
    }
};
