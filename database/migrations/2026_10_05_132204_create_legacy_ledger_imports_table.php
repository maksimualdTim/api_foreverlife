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
        Schema::create('legacy_ledger_imports', function (Blueprint $table) {
            $table->bigIncrements('id');

            $table->string('source', 32); // summs
            $table->unsignedBigInteger('legacy_id');

            $table->foreignId('transaction_id')
                ->nullable()
                ->constrained('ledger_transactions')
                ->restrictOnDelete();

            $table->foreignId('entry_id')
                ->nullable()
                ->constrained('ledger_entries')
                ->restrictOnDelete();

            $table->string('classification', 64);

            $table->jsonb('payload');

            $table->timestampTz('imported_at')->useCurrent();

            $table->unique(['source', 'legacy_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('legacy_ledger_imports');
    }
};
