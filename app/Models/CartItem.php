<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class CartItem extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['quantity' => 'integer'];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(PackageVariant::class, 'package_variant_id');
    }

    public function upgradeRule(): BelongsTo
    {
        return $this->belongsTo(PackageUpgradeRule::class, 'upgrade_rule_id');
    }

    public function entitlement(): BelongsTo
    {
        return $this->belongsTo(PackageEntitlement::class, 'entitlement_id');
    }
}
