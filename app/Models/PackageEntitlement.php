<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class PackageEntitlement extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['expires_at' => 'immutable_datetime', 'configuration' => 'array', 'activity_periods' => 'integer'];
    }

    /** Imported from the legacy system, where the package had no variant of the new catalog. */
    public function isLegacy(): bool
    {
        return $this->package_variant_id === null;
    }

    public function startPeriod(): BelongsTo
    {
        return $this->belongsTo(ActivityPeriod::class, 'start_period_id');
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(PackageVariant::class, 'package_variant_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class, 'order_item_id');
    }
}
