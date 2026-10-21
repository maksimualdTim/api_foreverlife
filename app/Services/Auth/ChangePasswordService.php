<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Enums\ChangePasswordResult;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class ChangePasswordService
{
    public function __construct(private readonly PasswordVerifier $passwordVerifier) {}

    public function change(
        User $user,
        string $currentPassword,
        string $newPassword,
    ): ChangePasswordResult {
        if (
            ! $this->passwordVerifier->verify($user, $currentPassword)
        ) {
            return ChangePasswordResult::InvalidCurrentPassword;
        }

        if (
            $this->passwordVerifier->verify($user, $newPassword)
        ) {
            return ChangePasswordResult::PasswordSameAsCurrent;
        }

        $user->forceFill([
            'password' => Hash::make(
                $newPassword,
            ),

            /*
             * Старые remember-me cookies
             * после смены пароля больше
             * не должны оставаться валидными.
             */
            'remember_token' => Str::random(60),
        ]);

        $user->save();

        return ChangePasswordResult::Success;
    }
}
