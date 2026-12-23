<?php

namespace App\Models;

use Database\Factories\ProductRegionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductRegion extends Model
{
    /** @use HasFactory<ProductRegionFactory> */
    use HasFactory;

    protected $fillable = ['region', 'price', 'pv', 'stock'];

    protected function casts(): array
    {
        return ['price' => 'decimal:2', 'pv' => 'decimal:2', 'stock' => 'integer'];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
