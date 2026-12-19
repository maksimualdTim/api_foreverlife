<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\UserRole;
use App\Enums\UserStatus;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    use HasFactory;
    use Notifiable;
    use SoftDeletes;

    protected $fillable = [
        'public_id',
        'market',
        'locale',
        'first_name',
        'last_name',
        'phone',
        'password',
        'sponsor_id',
        'balance',
        'gift_balance',
        'telegram_user_id',
        'telegram_username',
        'status',
        'role',
        'phone_verified_at',
        'activated_at',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'password' => 'hashed',

            'balance' => 'decimal:2',
            'gift_balance' => 'decimal:2',
            'balance_review_required' => 'boolean',
            'expected_income' => 'decimal:2',

            'current_rank' => 'integer',
            'miti_rank_override' => 'integer',

            'telegram_user_id' => 'integer',

            'status' => UserStatus::class,
            'role' => UserRole::class,

            'phone_verified_at' => 'immutable_datetime',
            'activated_at' => 'immutable_datetime',
            'banned_at' => 'datetime',

            'gift_received' => 'boolean',
            'gifted_at' => 'immutable_datetime',
        ];
    }

    public function shoppingMarket(): string
    {
        $phone = preg_replace('/\D/', '', $this->phone);

        return match (true) {
            str_starts_with($phone, '998') => 'UZ',
            str_starts_with($phone, '7') => 'KZ',
            default => $this->market,
        };
    }

    /**
     * SQL-аналог shoppingMarket(): страна по номеру телефона,
     * иначе по полю market.
     *
     * @param  Builder<User>  $query
     */
    #[Scope]
    protected function whereShoppingMarket(Builder $query, string $market): void
    {
        $query->whereRaw(
            <<<'SQL'
            CASE
                WHEN REGEXP_REPLACE(COALESCE(phone, ''), '\D', '', 'g') LIKE '998%' THEN 'UZ'
                WHEN REGEXP_REPLACE(COALESCE(phone, ''), '\D', '', 'g') LIKE '7%' THEN 'KZ'
                ELSE market
            END = ?
            SQL,
            [$market],
        );
    }

    public function isPartner(): bool
    {
        return $this->role === UserRole::Partner;
    }

    /** Partners send money within their country; administrators send it to any partner. */
    public function canTransferFunds(): bool
    {
        return $this->isPartner() || $this->role === UserRole::Admin;
    }

    public function sponsor(): BelongsTo
    {
        return $this->belongsTo(
            User::class,
            'sponsor_id',
        );
    }

    public function firstQualifyingPeriod(): BelongsTo
    {
        return $this->belongsTo(ActivityPeriod::class, 'first_qualifying_period_id');
    }

    public function personalPartners(): HasMany
    {
        return $this->hasMany(
            User::class,
            'sponsor_id',
        );
    }

    public function treeNode(): HasOne
    {
        return $this->hasOne(
            BinaryTreeNode::class,
            'user_id',
        );
    }

    public function telegramVerifications(): HasMany
    {
        return $this->hasMany(
            TelegramVerification::class,
            'user_id',
        );
    }

    public function rankHistory(): HasMany
    {
        return $this->hasMany(
            UserRankHistory::class,
            'user_id',
        );
    }

    public function binaryVolume(): HasOne
    {
        return $this->hasOne(
            BinaryTreeVolume::class,
            'user_id',
        );
    }

    public function ledgerAccount(): HasOne
    {
        return $this->hasOne(LedgerAccount::class, 'user_id')->where('asset_code', 'BALANCE');
    }
}
