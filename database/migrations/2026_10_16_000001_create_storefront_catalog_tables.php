<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            if (! Schema::hasColumn('users', 'gift_balance')) {
                $table->decimal('gift_balance', 18, 2)->default(0);
            }
            if (! Schema::hasColumn('users', 'balance_review_required')) {
                $table->boolean('balance_review_required')->default(false);
            }
        });
        DB::table('users')->where('balance', '<', 0)->update(['balance_review_required' => true]);
        Schema::create('regions', function (Blueprint $table): void {
            $table->id();
            $table->char('country', 2);
            $table->string('name');
            $table->string('legacy_source', 24)->nullable();
            $table->unsignedBigInteger('legacy_id')->nullable();
            $table->timestamps();
            $table->unique(['legacy_source', 'legacy_id']);
            $table->unique(['id', 'country']);
        });
        Schema::create('districts', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('region_id');
            $table->char('country', 2);
            $table->string('name');
            $table->string('legacy_source', 24)->nullable();
            $table->unsignedBigInteger('legacy_id')->nullable();
            $table->timestamps();
            $table->unique(['legacy_source', 'legacy_id']);
            $table->foreign(['region_id', 'country'])->references(['id', 'country'])->on('regions')->restrictOnDelete();
        });
        Schema::create('packages', function (Blueprint $table): void {
            $table->id();
            $table->string('slug')->unique();
            $table->string('name');
            $table->text('description')->nullable();
            $table->char('program', 1);
            $table->jsonb('prices');
            $table->decimal('pv', 18, 2);
            $table->unsignedSmallInteger('activity_periods');
            $table->string('image_path')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        Schema::create('package_variants', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('package_id')->constrained()->restrictOnDelete();
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('image_path')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        Schema::create('package_variant_products', function (Blueprint $table): void {
            $table->foreignId('package_variant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('quantity');
            $table->primary(['package_variant_id', 'product_id']);
        });
        Schema::create('package_upgrade_rules', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('source_variant_id')->constrained('package_variants')->restrictOnDelete();
            $table->foreignId('target_variant_id')->constrained('package_variants')->restrictOnDelete();
            $table->char('market', 2);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['source_variant_id', 'target_variant_id', 'market']);
        });
        Schema::create('package_upgrade_rule_products', function (Blueprint $table): void {
            $table->foreignId('package_upgrade_rule_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('quantity');
            $table->primary(['package_upgrade_rule_id', 'product_id']);
        });
        foreach (['regions' => "country IN ('UZ','KZ')", 'districts' => "country IN ('UZ','KZ')", 'packages' => "program IN ('B','C') AND pv >= 0 AND activity_periods > 0", 'package_variant_products' => 'quantity > 0', 'package_upgrade_rule_products' => 'quantity > 0', 'package_upgrade_rules' => "source_variant_id <> target_variant_id AND market IN ('UZ','KZ')"] as $table => $check) {
            DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$table}_values_check CHECK ({$check})");
        }
    }

    public function down(): void
    {
        foreach (['package_upgrade_rule_products', 'package_upgrade_rules', 'package_variant_products', 'package_variants', 'packages', 'districts', 'regions'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
