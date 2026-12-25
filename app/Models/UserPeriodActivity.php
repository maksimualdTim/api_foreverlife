<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class UserPeriodActivity extends Model
{
    use HasFactory;

    protected $guarded = [];

    public $timestamps = false;

    protected function casts(): array
    {
        return ['personal_pv' => 'decimal:2', 'personal_pv_without_upgrade' => 'decimal:2', 'left_pv' => 'decimal:2', 'right_pv' => 'decimal:2', 'left_pv_without_upgrade' => 'decimal:2', 'right_pv_without_upgrade' => 'decimal:2', 'cashback' => 'decimal:2', 'invite' => 'decimal:2', 'binary' => 'decimal:2', 'pool' => 'decimal:2', 'is_active' => 'boolean', 'expires_at' => 'immutable_datetime', 'recalculated_at' => 'immutable_datetime'];
    }

    public function period(): BelongsTo
    {
        return $this->belongsTo(ActivityPeriod::class, 'activity_period_id');
    }
}
