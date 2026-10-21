<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PaymeOrder extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'amount_usd' => 'decimal:2',
            'credited_usd' => 'decimal:2',
            'exchange_rate' => 'decimal:6',
            'fee_percent' => 'decimal:4',
            'target_payment_minor' => 'integer',
            'payment_amount_minor' => 'integer',
            'fee_amount_minor' => 'integer',
            'paid_at' => 'immutable_datetime',
            'refunded_at' => 'immutable_datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function ledgerTransaction(): BelongsTo
    {
        return $this->belongsTo(LedgerTransaction::class);
    }

    public function paymeTransactions(): HasMany
    {
        return $this->hasMany(PaymeTransaction::class);
    }
}
