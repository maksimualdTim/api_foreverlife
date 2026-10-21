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
        Schema::create('payme_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payme_order_id')->constrained('payme_orders')->restrictOnDelete();
            $table->string('payme_transaction_id', 24)->unique();
            $table->bigInteger('payme_time');
            $table->timestampTz('payme_time_datetime');
            $table->bigInteger('create_time');
            $table->bigInteger('perform_time')->nullable();
            $table->bigInteger('cancel_time')->nullable();
            $table->bigInteger('amount');
            $table->smallInteger('state')->default(1);
            $table->smallInteger('reason')->nullable();
            $table->jsonb('receivers')->nullable();
            $table->jsonb('request_data')->nullable();
            $table->timestampsTz();

            $table->index(['payme_order_id', 'state']);
            $table->index(['payme_time', 'id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('payme_transactions');
    }
};
