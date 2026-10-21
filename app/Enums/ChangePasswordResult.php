<?php

declare(strict_types=1);

namespace App\Enums;

enum ChangePasswordResult: string
{
    case Success = 'SUCCESS';

    case InvalidCurrentPassword =
        'INVALID_CURRENT_PASSWORD';

    case PasswordSameAsCurrent =
        'PASSWORD_SAME_AS_CURRENT';
}
