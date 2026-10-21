<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();

            $table->string('public_id', 8)->nullable();

            $table->string('first_name', 50);
            $table->string('last_name', 50);

            $table->string('phone', 32);
            $table->string('password');

            $table->unsignedBigInteger('sponsor_id')->nullable();

            $table->decimal('balance', 18, 2)->default(0);
            $table->decimal('gift_balance', 18, 2)->default(0);
            $table->boolean('balance_review_required')->default(false);

            $table->bigInteger('telegram_user_id')->nullable();
            $table->string('telegram_username')->nullable();

            $table->string('status', 20)->default('pending');
            $table->string('role', 20)->default('partner');

            $table->smallInteger('current_rank')
                ->default(-1)
                ->nullable()
                ->index();
            $table
                ->decimal('expected_income', 20, 2)
                ->default(0);

            $table
                ->timestampTz('banned_at')
                ->nullable()
                ->index();

            $table
                ->foreignId('banned_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->string('market', 2);

            $table->timestampTz('phone_verified_at')->nullable();
            $table->timestampTz('activated_at')->nullable();

            /*
             * Needed by Laravel's "remember me" authentication.
             */
            $table->rememberToken();

            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->softDeletesTz();

            $table->unique(
                ['public_id', 'market'],
                'users_public_id_unique',
            );

            $table->unique(
                ['phone', 'market'],
                'users_phone_unique',
            );

            $table->unique(
                'telegram_user_id',
                'users_telegram_user_id_unique',
            );

            $table->index(
                'sponsor_id',
                'users_sponsor_id_idx',
            );

            $table->index(
                'status',
                'users_status_idx',
            );

            $table->index(
                'role',
                'users_role_idx',
            );

            $table
                ->foreign(
                    'sponsor_id',
                    'users_sponsor_id_fk',
                )
                ->references('id')
                ->on('users')
                ->restrictOnDelete();
        });

        DB::statement(<<<'SQL'
            ALTER TABLE users
            ADD CONSTRAINT users_status_check
            CHECK (
                status IN (
                    'pending',
                    'active',
                    'blocked'
                )
            )
        SQL);

        DB::statement(<<<'SQL'
            ALTER TABLE users
            ADD CONSTRAINT users_role_check
            CHECK (
                role IN (
                    'partner',
                    'admin',
                    'storekeeper',
                    'manager',
                    'accountant'
                )
            )
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('users');
    }
};
