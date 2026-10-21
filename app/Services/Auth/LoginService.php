<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Enums\LoginResult;
use App\Enums\UserStatus;
use App\Models\User;
use Illuminate\Support\Collection;

final class LoginService
{
    public function __construct(
        private readonly PasswordVerifier $passwordVerifier,
    ) {}

    public function login(
        string $phone,
        string $password,
    ): LoginAttempt {
        /** @var Collection<int, User> $users */
        $users = User::query()
            ->where('phone', $phone)
            ->orderByRaw("
                CASE
                    WHEN market = 'UZ' THEN 0
                    ELSE 1
                END
            ")
            ->orderBy('id')
            ->get();

        /*
         * Не раскрываем, существует ли номер.
         */
        if ($users->isEmpty()) {
            return LoginAttempt::result(
                LoginResult::InvalidCredentials,
            );
        }

        /*
         * Пароль проверяем по каждому аккаунту,
         * связанному с этим номером.
         *
         * Нельзя проверить пароль одного аккаунта
         * и после этого разрешить вход во все аккаунты
         * с таким телефоном.
         */
        $verified = $users
            ->filter(
                fn (User $user): bool => $this->passwordVerifier->verify(
                    $user,
                    $password,
                ),
            )
            ->values();

        if ($verified->isEmpty()) {
            return LoginAttempt::result(
                LoginResult::InvalidCredentials,
            );
        }

        /*
         * STAFF имеет приоритет.
         *
         * Для admin/manager/accountant/storekeeper
         * выбора market не показываем.
         */
        $staffUsers = $verified
            ->filter(
                fn (User $user): bool => ! $user->isPartner(),
            )
            ->values();

        if ($staffUsers->isNotEmpty()) {
            return $this->loginStaff(
                users: $staffUsers,
                password: $password,
            );
        }

        /*
         * Если сюда дошли — все совпавшие credentials
         * относятся к partner accounts.
         */
        $activePartners = $verified
            ->filter(
                static fn (User $user): bool => $user->status
                    === UserStatus::Active,
            )
            ->values();

        if ($activePartners->isEmpty()) {
            if (
                $verified->contains(
                    static fn (User $user): bool => $user->status
                        === UserStatus::Blocked,
                )
            ) {
                return LoginAttempt::result(
                    LoginResult::AccountBlocked,
                );
            }

            return LoginAttempt::result(
                LoginResult::AccountNotActive,
            );
        }

        /*
         * Один доступный partner account:
         * никакого лишнего шага.
         */
        if ($activePartners->count() === 1) {
            /** @var User $user */
            $user = $activePartners->first();

            $this->passwordVerifier
                ->rehashIfNeeded(
                    $user,
                    $password,
                );

            return LoginAttempt::success($user);
        }

        /*
         * Несколько веток.
         *
         * Пароль уже доказан.
         *
         * Для legacy hash можно безопасно сделать
         * upgrade сейчас, пока plaintext password
         * ещё доступен.
         */
        foreach ($activePartners as $user) {
            $this->passwordVerifier
                ->rehashIfNeeded(
                    $user,
                    $password,
                );
        }

        return LoginAttempt::branchSelection(
            $activePartners->all(),
        );
    }

    public function loginSelectedPartner(
        int $userId,
    ): LoginAttempt {
        $user = User::query()
            ->find($userId);

        if ($user === null) {
            return LoginAttempt::result(LoginResult::InvalidCredentials);
        }

        if (! $user->isPartner()) {
            return LoginAttempt::result(LoginResult::InvalidCredentials);
        }

        if (
            $user->status
            === UserStatus::Blocked
        ) {
            return LoginAttempt::result(LoginResult::AccountBlocked);
        }

        if (
            $user->status
            !== UserStatus::Active
        ) {
            return LoginAttempt::result(LoginResult::AccountNotActive);
        }

        /*
         * Здесь пароль повторно не нужен:
         *
         * userId приходит не напрямую от клиента,
         * а разрешается через pending auth session.
         */
        return LoginAttempt::success($user);
    }

    private function loginStaff(
        Collection $users,
        string $password,
    ): LoginAttempt {
        $active = $users
            ->filter(
                static fn (User $user): bool => $user->status
                    === UserStatus::Active,
            )
            ->values();

        if ($active->isEmpty()) {
            if (
                $users->contains(
                    static fn (User $user): bool => $user->status
                        === UserStatus::Blocked,
                )
            ) {
                return LoginAttempt::result(
                    LoginResult::AccountBlocked,
                );
            }

            return LoginAttempt::result(
                LoginResult::AccountNotActive,
            );
        }

        /*
         * Временно выбираем canonical staff account.
         *
         * UZ имеет приоритет из-за ORDER BY выше.
         *
         * Когда staff accounts объединятся,
         * этот специальный код можно удалить.
         */
        /** @var User $user */
        $user = $active->first();

        $this->passwordVerifier
            ->rehashIfNeeded(
                $user,
                $password,
            );

        return LoginAttempt::success($user);
    }
}
