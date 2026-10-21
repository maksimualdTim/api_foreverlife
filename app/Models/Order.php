<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class Order extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['exchange_rate' => 'decimal:4', 'original_total' => 'decimal:2', 'total' => 'decimal:2', 'pv' => 'decimal:2', 'product_count' => 'integer', 'delivery_snapshot' => 'array', 'user_snapshot' => 'array', 'converted_at' => 'immutable_datetime', 'delivered_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function period(): BelongsTo
    {
        return $this->belongsTo(ActivityPeriod::class, 'activity_period_id');
    }

    public function getRouteKeyName(): string
    {
        return 'public_id';
    }
}
