<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\MitiEventType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

final class MitiEvent extends Model
{
    use SoftDeletes;

    protected $fillable = ['language', 'author_id', 'title', 'event_type', 'starts_at', 'join_url', 'is_active', 'legacy_id'];

    protected function casts(): array
    {
        return ['event_type' => MitiEventType::class, 'starts_at' => 'immutable_datetime', 'is_active' => 'boolean', 'legacy_id' => 'integer'];
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }
}
