<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\TelegramVerificationPurpose;
use Database\Factories\TelegramVerificationFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TelegramVerification extends Model
{
    /** @use HasFactory<TelegramVerificationFactory> */
    use HasFactory;

    protected $guarded = [];

    protected $hidden = ['token_hash', 'otp_hash'];

    protected function casts(): array
    {
        return [
            'purpose' => TelegramVerificationPurpose::class,
            'telegram_user_id' => 'integer',
            'attempts' => 'integer',
            'expires_at' => 'immutable_datetime',
            'otp_expires_at' => 'immutable_datetime',
            'contact_verified_at' => 'immutable_datetime',
            'bound_at' => 'immutable_datetime',
            'verified_at' => 'immutable_datetime',
            'consumed_at' => 'immutable_datetime',
            'revoked_at' => 'immutable_datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
