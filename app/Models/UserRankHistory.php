<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserRankHistory extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'user_rank_history';

    protected $fillable = [
        'user_id',
        'rank',
        'awarded_at',
    ];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'rank' => 'integer',

            'awarded_at' => 'immutable_datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(
            User::class,
            'user_id',
        );
    }
}
