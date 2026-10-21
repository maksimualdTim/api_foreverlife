<?php

declare(strict_types=1);

namespace App\Enums;

enum LoginResult: string
{
    case Success = 'SUCCESS';

    case InvalidCredentials = 'INVALID_CREDENTIALS';

    case AccountNotActive = 'ACCOUNT_NOT_ACTIVE';

    case AccountBlocked = 'ACCOUNT_BLOCKED';

    case BranchSelectionRequired = 'branch_selection_required';
}
