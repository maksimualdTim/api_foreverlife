<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Free top-ups of an administrator's own balance, confirmed with a Telegram code bound to the amount. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admin_top_ups', function (Blueprint $table): void {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->decimal('amount', 18, 2);
            $table->string('otp_hash')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestampTz('expires_at');
            $table->timestampTz('confirmed_at')->nullable();
            $table->timestampTz('revoked_at')->nullable();
            $table->foreignId('ledger_transaction_id')->nullable()->constrained()->restrictOnDelete();
            $table->timestampsTz();
            $table->index(['user_id', 'created_at']);
        });
        DB::statement('ALTER TABLE admin_top_ups ADD CONSTRAINT admin_top_ups_values_check CHECK (amount > 0 AND (confirmed_at IS NULL OR ledger_transaction_id IS NOT NULL))');
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_top_ups');
    }
};
