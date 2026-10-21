<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Impersonation moves from the browser session to the token: a token issued
 * to an administrator acting as a partner records that administrator.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mobile_tokens', function (Blueprint $table): void {
            $table->foreignId('impersonator_id')->nullable()->after('user_id')->constrained('users')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('mobile_tokens', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('impersonator_id');
        });
    }
};
