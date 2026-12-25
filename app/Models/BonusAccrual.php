<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One frozen bonus line calculated by a scheduled accrual run, before it is credited to a wallet.
 */
final class BonusAccrual extends Model
{
    protected $guarded = [];

    public $timestamps = false;

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'over_limit_amount' => 'decimal:2', 'calculation' => 'array', 'created_at' => 'immutable_datetime'];
    }
}
