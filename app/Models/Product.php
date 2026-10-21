<?php

namespace App\Models;

use Database\Factories\ProductFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Product extends Model
{
    /** @use HasFactory<ProductFactory> */
    use HasFactory;

    protected $fillable = ['slug', 'category_id', 'sku', 'translations', 'gallery'];

    protected function casts(): array
    {
        return ['translations' => 'array', 'gallery' => 'array'];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(ProductCategory::class, 'category_id');
    }

    public function regions(): HasMany
    {
        return $this->hasMany(ProductRegion::class);
    }

    /**
     * Slug of the product's category; kept for code written when categories
     * were a fixed `category_key` column (perfumery / cosmetics).
     *
     * @return Attribute<string|null, never>
     */
    protected function categoryKey(): Attribute
    {
        return Attribute::get(fn (): ?string => $this->category?->slug);
    }
}
