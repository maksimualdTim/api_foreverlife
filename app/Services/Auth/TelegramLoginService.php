<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Enums\LoginResult;
use App\Enums\UserStatus;
use App\Models\TelegramSubscriber;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Sign-in with Telegram Login. Accounts are found by the phone number
 * Telegram verified, never by the Telegram user id; the id of the Telegram
 * account used to sign in is then saved on the account for the bot.
 */
final class TelegramLoginService
{
    /**
     * InvalidCredentials means no account uses this phone number: the person
     * has to register first.
     */
    public function login(string $phone): LoginAttempt
    {
        /** @var Collection<int, User> $users */
        $users = User::query()->where('phone', $phone)
            ->orderByRaw("CASE WHEN market = 'UZ' THEN 0 ELSE 1 END")->orderBy('id')->get();

        if ($users->isEmpty()) {
            return LoginAttempt::result(LoginResult::InvalidCredentials);
        }

        // Staff accounts take priority and never choose a market.
        $staff = $users->reject(fn (User $user): bool => $user->isPartner())->values();
        $candidates = $staff->isNotEmpty() ? $staff : $users;
        $available = $candidates->filter(fn (User $user): bool => $this->available($user))->values();

        if ($available->isEmpty()) {
            return LoginAttempt::result($candidates->contains(
                fn (User $user): bool => $user->status === UserStatus::Blocked || $user->banned_at !== null,
            ) ? LoginResult::AccountBlocked : LoginResult::AccountNotActive);
        }

        if ($available->count() === 1 || $staff->isNotEmpty()) {
            return LoginAttempt::success($available->first());
        }

        return LoginAttempt::branchSelection($available->all());
    }

    /**
     * Saves the Telegram account the person signed in with. A Telegram id
     * belongs to one account at a time, so it moves from any other account
     * (another market of the same phone, or a previous phone number).
     *
     * @param  array{id: int, username: ?string}  $telegram
     */
    public function attach(User $user, array $telegram): User
    {
        return DB::transaction(function () use ($user, $telegram): User {
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['telegram:'.$telegram['id']]);
            User::withTrashed()->where('telegram_user_id', $telegram['id'])->whereKeyNot($user->id)
                ->update(['telegram_user_id' => null, 'telegram_username' => null]);
            $user->forceFill(['telegram_user_id' => $telegram['id'], 'telegram_username' => $telegram['username']])->save();
            TelegramSubscriber::query()->where('telegram_user_id', $telegram['id'])->update(['user_id' => $user->id, 'updated_at' => now()]);

            return $user;
        });
    }

    private function available(User $user): bool
    {
        return $user->status === UserStatus::Active && $user->banned_at === null;
    }
}
