<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\MitiBroadcastStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** An admin message sent through the bot to every active subscriber. */
final class MitiBroadcast extends Model
{
    protected $fillable = [
        'text', 'file_disk', 'file_path', 'file_name', 'file_mime', 'file_size', 'file_kind', 'telegram_file_id', 'status',
        'total_recipients', 'sent_count', 'failed_count', 'blocked_count', 'last_error', 'created_by', 'started_at',
        'completed_at', 'legacy_id',
    ];

    protected function casts(): array
    {
        return [
            'status' => MitiBroadcastStatus::class,
            'file_size' => 'integer',
            'total_recipients' => 'integer',
            'sent_count' => 'integer',
            'failed_count' => 'integer',
            'blocked_count' => 'integer',
            'started_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
        ];
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(MitiBroadcastDelivery::class, 'broadcast_id');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
