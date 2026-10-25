<?php

declare(strict_types=1);

namespace App\Services\Telegram;

use App\Models\TelegramSubscriber;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Links a Telegram identity to an account. It is called only after both are
 * proven in the same request: the account by its access token (a password
 * sign-in inside the Mini App) and the Telegram user by verified initData.
 * Names, usernames or phone numbers are never used to match accounts.
 */
final class TelegramAccountLinker
{
    /** @param array{id: int, username: ?string} $telegram */
    public function link(User $user, array $telegram): User
    {
        return DB::transaction(function () use ($user, $telegram): User {
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['telegram:'.$telegram['id']]);
            $user = User::query()->lockForUpdate()->findOrFail($user->id);

            if ($user->telegram_user_id !== null && $user->telegram_user_id !== $telegram['id']) {
                throw ValidationException::withMessages(['init_data' => __('miti.telegramOtherAccountLinked')]);
            }
            if (User::withTrashed()->where('telegram_user_id', $telegram['id'])->whereKeyNot($user->id)->exists()) {
                throw ValidationException::withMessages(['init_data' => __('messages.telegramAlreadyLinked')]);
            }

            $user->forceFill(['telegram_user_id' => $telegram['id'], 'telegram_username' => $telegram['username']])->save();
            TelegramSubscriber::query()->where('telegram_user_id', $telegram['id'])->update(['user_id' => $user->id, 'updated_at' => now()]);

            return $user;
        });
    }
}
