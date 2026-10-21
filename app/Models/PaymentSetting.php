<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaymentSetting extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'usd_uzs_rate' => 'decimal:4',
            'usd_kzt_rate' => 'decimal:4',
            'office_maintenance_enabled' => 'boolean',
        ];
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by_user_id');
    }
}
