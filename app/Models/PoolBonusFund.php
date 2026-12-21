<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The pool bonus fund of one tier in one accrual run: rate × company PV, split equally among the qualified partners.
 */
final class PoolBonusFund extends Model
{
    protected $guarded = [];

    public $timestamps = false;

    protected function casts(): array
    {
        return ['minimum_branch_pv' => 'decimal:2', 'rate' => 'decimal:2', 'company_pv' => 'decimal:2', 'fund' => 'decimal:2', 'share' => 'decimal:2',
            'rank' => 'integer', 'participants' => 'integer', 'created_at' => 'immutable_datetime'];
    }

    public function settlement(): BelongsTo
    {
        return $this->belongsTo(BonusSettlement::class, 'bonus_settlement_id');
    }
}
