<?php

declare(strict_types=1);

namespace App\Enums;

enum WalletType: string
{
    case RegularBalance = 'regular_balance';
    case GiftBalance = 'gift_balance';

    public function column(): string
    {
        return $this === self::RegularBalance ? 'balance' : 'gift_balance';
    }

    public function asset(): string
    {
        return $this === self::RegularBalance ? 'BALANCE' : 'GIFT_BALANCE';
    }
}
