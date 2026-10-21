<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Product categories become an admin-managed table. Existing products keep
 * their section: category_key values turn into category rows (names copied
 * from the website.types translations) and products point at them.
 */
return new class extends Migration
{
    /** @var array<string, array{sort_order: int, translations: array<string, array{name: string}>}> */
    private const KNOWN = [
        'perfumery' => ['sort_order' => 10, 'translations' => ['ru' => ['name' => 'Парфюмерия'], 'uz' => ['name' => 'Parfyumeriya'], 'kk' => ['name' => 'Парфюмерия']]],
        'cosmetics' => ['sort_order' => 20, 'translations' => ['ru' => ['name' => 'Уход за собой'], 'uz' => ['name' => 'Shaxsiy parvarish'], 'kk' => ['name' => 'Жеке күтім']]],
    ];

    public function up(): void
    {
        DB::select("SELECT pg_advisory_xact_lock(hashtextextended('commerce-catalog', 0))");
        Schema::create('product_categories', function (Blueprint $table): void {
            $table->id();
            $table->string('slug', 80)->unique();
            $table->jsonb('translations');
            $table->string('image_path')->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        $keys = DB::table('products')->distinct()->orderBy('category_key')->pluck('category_key')->all();
        $slugs = array_values(array_unique([...array_keys(self::KNOWN), ...$keys]));
        foreach ($slugs as $index => $slug) {
            $known = self::KNOWN[$slug] ?? ['sort_order' => 100 + $index, 'translations' => array_fill_keys(['ru', 'uz', 'kk'], ['name' => $slug])];
            DB::table('product_categories')->insert(['slug' => $slug, 'translations' => json_encode($known['translations'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'sort_order' => $known['sort_order'], 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        }

        Schema::table('products', function (Blueprint $table): void {
            $table->foreignId('category_id')->nullable()->constrained('product_categories')->restrictOnDelete();
        });
        DB::statement('UPDATE products SET category_id = product_categories.id FROM product_categories WHERE product_categories.slug = products.category_key');
        Schema::table('products', function (Blueprint $table): void {
            $table->foreignId('category_id')->nullable(false)->change();
            $table->dropColumn('category_key');
        });
    }

    /** Restores category_key from the category slug; categories created by administrators are dropped. */
    public function down(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->string('category_key', 24)->nullable();
        });
        DB::statement('UPDATE products SET category_key = LEFT(product_categories.slug, 24) FROM product_categories WHERE product_categories.id = products.category_id');
        Schema::table('products', function (Blueprint $table): void {
            $table->string('category_key', 24)->nullable(false)->change();
            $table->dropConstrainedForeignId('category_id');
        });
        Schema::dropIfExists('product_categories');
    }
};
