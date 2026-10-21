<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bonus_settings', function (Blueprint $table): void {
            $table->id();
            $table->jsonb('cashback_tiers');
            $table->foreignId('updated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
        DB::table('bonus_settings')->insert(['cashback_tiers' => json_encode([['minimum' => '0', 'rate' => '30'], ['minimum' => '150', 'rate' => '40'], ['minimum' => '500.01', 'rate' => '50']], JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);
        Schema::create('activity_periods', function (Blueprint $table): void {
            $table->id();
            $table->timestampTz('starts_at')->unique();
            $table->timestampTz('ends_at')->unique();
            $table->string('status', 16)->default('open');
            $table->jsonb('cashback_tiers');
            $table->timestampsTz();
        });
        Schema::table('users', function (Blueprint $table): void {
            $table->foreignId('first_qualifying_period_id')->nullable()->constrained('activity_periods')->restrictOnDelete();
        });
        Schema::create('orders', function (Blueprint $table): void {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->uuid('idempotency_key')->unique();
            $table->char('request_hash', 64);
            $table->string('type', 24);
            $table->string('status', 16)->default('processing');
            $table->string('wallet', 24);
            $table->char('market', 2);
            $table->char('currency', 3);
            $table->decimal('exchange_rate', 18, 4);
            $table->decimal('original_total', 18, 2);
            $table->decimal('total', 18, 2);
            $table->decimal('pv', 18, 2);
            $table->unsignedInteger('product_count');
            $table->foreignId('region_id')->constrained()->restrictOnDelete();
            $table->foreignId('district_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('delivery_method', 24);
            $table->jsonb('delivery_snapshot');
            $table->jsonb('user_snapshot');
            $table->foreignId('activity_period_id')->constrained()->restrictOnDelete();
            $table->foreignId('ledger_transaction_id')->nullable()->constrained()->restrictOnDelete();
            $table->timestampTz('converted_at');
            $table->timestampTz('delivered_at')->nullable();
            $table->timestampsTz();
            $table->index(['user_id', 'id']);
            $table->index(['status', 'id']);
        });
        Schema::create('order_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->constrained()->restrictOnDelete();
            $table->string('type', 24);
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('package_variant_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('name');
            $table->string('sku')->default('');
            $table->string('image')->nullable();
            $table->unsignedInteger('quantity');
            $table->decimal('original_price', 18, 2);
            $table->decimal('converted_price', 18, 6);
            $table->decimal('line_total', 18, 2);
            $table->decimal('pv', 18, 2);
            $table->jsonb('snapshot');
            $table->jsonb('contents');
        });
        Schema::create('package_entitlements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('order_item_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('package_variant_id')->constrained()->restrictOnDelete();
            $table->foreignId('start_period_id')->constrained('activity_periods')->restrictOnDelete();
            $table->char('program', 1);
            $table->unsignedSmallInteger('activity_periods');
            $table->timestampTz('expires_at');
            $table->foreignId('upgrade_item_id')->nullable()->unique()->constrained('order_items')->restrictOnDelete();
            $table->jsonb('configuration');
            $table->timestampsTz();
            $table->index(['user_id', 'expires_at']);
        });
        Schema::create('pv_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('order_item_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('activity_period_id')->constrained()->restrictOnDelete();
            $table->decimal('amount', 18, 2);
            $table->boolean('is_upgrade')->default(false);
            $table->timestampTz('occurred_at');
            $table->index(['activity_period_id', 'user_id']);
            $table->index(['user_id', 'occurred_at']);
        });
        Schema::create('cart_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('line_key', 100);
            $table->string('type', 24);
            $table->foreignId('product_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('package_variant_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('upgrade_rule_id')->nullable()->constrained('package_upgrade_rules')->cascadeOnDelete();
            $table->foreignId('entitlement_id')->nullable()->constrained('package_entitlements')->cascadeOnDelete();
            $table->unsignedInteger('quantity');
            $table->timestamps();
            $table->unique(['user_id', 'line_key']);
        });
        Schema::create('favorites', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('package_id')->nullable()->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['user_id', 'product_id']);
            $table->unique(['user_id', 'package_id']);
        });
        DB::statement("ALTER TABLE cart_items ADD CONSTRAINT cart_item_kind_check CHECK (quantity > 0 AND ((type='product_purchase' AND product_id IS NOT NULL AND package_variant_id IS NULL AND upgrade_rule_id IS NULL AND entitlement_id IS NULL) OR (type='package_purchase' AND product_id IS NULL AND package_variant_id IS NOT NULL AND upgrade_rule_id IS NULL AND entitlement_id IS NULL AND quantity=1) OR (type='package_upgrade' AND product_id IS NULL AND package_variant_id IS NULL AND upgrade_rule_id IS NOT NULL AND entitlement_id IS NOT NULL AND quantity=1)))");
        DB::statement('ALTER TABLE favorites ADD CONSTRAINT favorites_kind_check CHECK ((product_id IS NULL) <> (package_id IS NULL))');
        DB::statement("ALTER TABLE orders ADD CONSTRAINT orders_values_check CHECK (total >= 0 AND pv >= 0 AND original_total >= 0 AND exchange_rate > 0 AND wallet IN ('regular_balance','gift_balance') AND status IN ('processing','delivered'))");
        DB::statement('ALTER TABLE pv_events ADD CONSTRAINT pv_amount_check CHECK (amount > 0)');
        DB::statement("ALTER TABLE activity_periods ADD CONSTRAINT period_values_check CHECK (ends_at > starts_at AND status IN ('open','calculating','settled'))");
    }

    public function down(): void
    {
        foreach (['favorites', 'cart_items', 'pv_events', 'package_entitlements', 'order_items', 'orders'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('users', fn (Blueprint $table) => $table->dropConstrainedForeignId('first_qualifying_period_id'));
        Schema::dropIfExists('activity_periods');
        Schema::dropIfExists('bonus_settings');
    }
};
