<?php

declare(strict_types=1);

namespace App\Enums;

enum PaymentCurrency: string
{
    case UZS = 'UZS';
    case KZT = 'KZT';

    public function numericCode(): string
    {
        return match ($this) {
            self::UZS => '860',
            self::KZT => '398',
        };
    }

    public function exchangeRateColumn(): string
    {
        return match ($this) {
            self::UZS => 'usd_uzs_rate',
            self::KZT => 'usd_kzt_rate',
        };
    }
}
