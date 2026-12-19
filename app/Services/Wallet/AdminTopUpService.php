<?php

declare(strict_types=1);

namespace App\Services\Wallet;

use App\Enums\UserRole;
use App\Enums\WalletType;
use App\Models\AdminTopUp;
use App\Models\User;
use App\Services\Telegram\TelegramBot;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Free top-up of an administrator's own balance (legacy /api/admin/balance/replenish). Nothing is credited until
 * the one-time code sent to the administrator's Telegram is entered; the code is valid for its amount only.
 */
final class AdminTopUpService
{
    public const TTL_MINUTES = 5;

    public const MAX_ATTEMPTS = 5;

    public function __construct(private readonly TelegramBot $bot, private readonly WalletPostingService $wallets) {}

    /** Sends a new code; codes requested earlier stop working. */
    public function request(User $admin, string $amount): AdminTopUp
    {
        if ($admin->telegram_user_id === null) {
            throw ValidationException::withMessages(['amount' => __('messages.adminTopUpTelegramRequired')]);
        }
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $topUp = DB::transaction(function () use ($admin, $amount, $code): AdminTopUp {
            $this->lockAdmin($admin);
            AdminTopUp::where('user_id', $admin->id)->whereNull('confirmed_at')->whereNull('revoked_at')->update(['revoked_at' => now(), 'otp_hash' => null]);

            return AdminTopUp::create(['public_id' => (string) Str::ulid(), 'user_id' => $admin->id, 'amount' => $amount, 'otp_hash' => Hash::make($code), 'expires_at' => now()->addMinutes(self::TTL_MINUTES)]);
        });
        try {
            $this->bot->sendMessage($admin->telegram_user_id, __('messages.adminTopUpCode', ['amount' => $topUp->amount, 'code' => $code, 'minutes' => self::TTL_MINUTES]), ['parse_mode' => 'Markdown']);
        } catch (Throwable $exception) {
            $topUp->update(['revoked_at' => now(), 'otp_hash' => null]);

            throw $exception;
        }

        return $topUp;
    }

    /** Credits the balance once the code matches. Returns the new balance. */
    public function confirm(User $admin, AdminTopUp $topUp, string $code): string
    {
        // Errors are thrown after the commit so that a failed attempt stays counted.
        [$error, $balance] = DB::transaction(function () use ($admin, $topUp, $code): array {
            $admin = $this->lockAdmin($admin);
            $topUp = AdminTopUp::whereKey($topUp->id)->where('user_id', $admin->id)->lockForUpdate()->firstOrFail();
            if ($topUp->otp_hash === null || ! $topUp->expires_at->isFuture()) {
                return ['otpExpired', null];
            }
            if ($topUp->attempts >= self::MAX_ATTEMPTS) {
                return ['adminTopUpAttempts', null];
            }
            if (! Hash::check($code, $topUp->otp_hash)) {
                $topUp->increment('attempts');

                return [$topUp->attempts >= self::MAX_ATTEMPTS ? 'adminTopUpAttempts' : 'otpInvalid', null];
            }
            $transaction = $this->wallets->post($admin, WalletType::RegularBalance, $topUp->amount, 'admin_top_up', $topUp->public_id, ['admin_top_up_id' => $topUp->id]);
            $topUp->update(['confirmed_at' => now(), 'otp_hash' => null, 'ledger_transaction_id' => $transaction->id]);

            return [null, (string) $admin->fresh()->balance];
        });
        if ($error !== null) {
            throw ValidationException::withMessages(['code' => __('messages.'.$error)]);
        }

        return $balance;
    }

    private function lockAdmin(User $admin): User
    {
        $admin = User::whereKey($admin->id)->lockForUpdate()->firstOrFail();
        if ($admin->role !== UserRole::Admin) {
            throw new AuthorizationException;
        }

        return $admin;
    }
}
