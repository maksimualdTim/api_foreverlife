<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaymeTransaction extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'payme_time' => 'integer',
            'payme_time_datetime' => 'immutable_datetime',
            'create_time' => 'integer',
            'perform_time' => 'integer',
            'cancel_time' => 'integer',
            'amount' => 'integer',
            'state' => 'integer',
            'reason' => 'integer',
            'receivers' => 'array',
            'request_data' => 'array',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(PaymeOrder::class, 'payme_order_id');
    }
}
