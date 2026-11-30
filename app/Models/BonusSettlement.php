<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class BonusSettlement extends Model
{
    use HasFactory;

    protected $guarded = [];

    public $timestamps = false;

    protected function casts(): array
    {
        return ['run_at' => 'immutable_datetime', 'started_at' => 'immutable_datetime', 'calculated_at' => 'immutable_datetime', 'completed_at' => 'immutable_datetime', 'totals' => 'array'];
    }

    public function period(): BelongsTo
    {
        return $this->belongsTo(ActivityPeriod::class, 'activity_period_id');
    }
}
