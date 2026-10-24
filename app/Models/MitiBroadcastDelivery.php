<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\MitiDeliveryStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class MitiBroadcastDelivery extends Model
{
    protected $fillable = ['broadcast_id', 'subscriber_id', 'status', 'attempts', 'telegram_message_id', 'last_error', 'sent_at'];

    protected function casts(): array
    {
        return ['status' => MitiDeliveryStatus::class, 'attempts' => 'integer', 'sent_at' => 'immutable_datetime'];
    }

    public function broadcast(): BelongsTo
    {
        return $this->belongsTo(MitiBroadcast::class, 'broadcast_id');
    }

    public function subscriber(): BelongsTo
    {
        return $this->belongsTo(TelegramSubscriber::class, 'subscriber_id');
    }
}
