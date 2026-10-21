<?php

declare(strict_types=1);

namespace App\Enums;

enum UserRole: string
{
    case Partner = 'partner';
    case Admin = 'admin';
    case Storekeeper = 'storekeeper';
    case Manager = 'manager';
    case Accountant = 'accountant';
}
