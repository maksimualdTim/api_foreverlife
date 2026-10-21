<?php

declare(strict_types=1);

namespace App\Enums;

enum TelegramVerificationPurpose: string
{
    case Registration = 'registration';
    case PasswordReset = 'password_reset';
}
