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
        Schema::create('payme_orders', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('ledger_transaction_id')->nullable()->unique()->constrained('ledger_transactions')->restrictOnDelete();
            $table->string('user_name_snapshot', 160);
            $table->string('phone_snapshot', 32);
            $table->string('locale_snapshot', 2)->default('ru');
            $table->decimal('amount_usd', 18, 2);
            $table->decimal('credited_usd', 18, 2)->nullable();
            $table->string('phone_region', 2);
            $table->string('payment_currency', 3);
            $table->string('payment_currency_numeric_code', 3);
            $table->decimal('exchange_rate', 18, 6);
            $table->decimal('fee_percent', 7, 4);
            $table->bigInteger('target_payment_minor');
            $table->bigInteger('payment_amount_minor');
            $table->bigInteger('fee_amount_minor');
            $table->string('status', 16)->default('pending');
            $table->timestampTz('paid_at')->nullable();
            $table->timestampTz('refunded_at')->nullable();
            $table->timestampsTz();

            $table->index(['user_id', 'created_at']);
            $table->index(['status', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('payme_orders');
    }
};
