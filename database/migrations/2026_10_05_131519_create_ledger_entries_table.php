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
        Schema::create('ledger_entries', function (Blueprint $table) {
            $table->bigIncrements('id');

            $table->foreignId('transaction_id')
                ->constrained('ledger_transactions')
                ->restrictOnDelete();

            $table->foreignId('account_id')
                ->constrained('ledger_accounts')
                ->restrictOnDelete();

            // + = приход
            // - = расход
            //
            // НИКАКИХ float.
            $table->decimal('amount', 20, 2);

            /*
            * Это read metadata конкретно для этой стороны транзакции.
            *
            * Оно позволит очень легко строить банковский feed.
            */
            $table->string('counterparty_type', 16)->nullable();
            // user | system | external

            $table->foreignId('counterparty_user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->string('counterparty_name', 160)->nullable();

            $table->string('counterparty_tenant', 8)->nullable();

            /*
            * Дублируем occurred_at намеренно.
            *
            * Тогда индекс списка конкретного пользователя
            * становится очень дешёвым.
            */
            $table->timestampTz('occurred_at');

            $table->jsonb('metadata')->nullable();

            $table->timestampTz('created_at')->useCurrent();

            $table->index([
                'account_id',
                'occurred_at',
                'id',
            ]);
        });

        DB::statement('
            ALTER TABLE ledger_entries
            ADD CONSTRAINT ledger_entries_amount_check
            CHECK (amount <> 0)
        ');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ledger_entries');
    }
};
