<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

final class PackageUpgradeRule extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'allows_legacy' => 'boolean'];
    }

    public function sourceVariant(): BelongsTo
    {
        return $this->belongsTo(PackageVariant::class, 'source_variant_id');
    }

    public function targetVariant(): BelongsTo
    {
        return $this->belongsTo(PackageVariant::class, 'target_variant_id');
    }

    public function products(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'package_upgrade_rule_products')->withPivot('quantity');
    }
}
