<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A travel or car (auto) bonus earned by reaching a rank (legacy `sa`).
 * Travel slots are marked as used by an administrator once the trip is taken.
 */
final class RankReward extends Model
{
    use HasFactory;

    public const TYPE_TRAVEL = 'travel';

    public const TYPE_AUTO = 'auto';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['rank' => 'integer', 'slot' => 'integer', 'amount' => 'decimal:2', 'awarded_at' => 'immutable_datetime', 'is_traveled' => 'boolean', 'traveled_at' => 'immutable_datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
