<?php

declare(strict_types=1);

namespace App\Enums;

enum PartnerRank: int
{
    case None = -1;

    case Partner = 0;
    case Leader = 1;
    case Bronze = 2;
    case Silver = 3;
    case Gold = 4;
    case Platinum = 5;
    case Ruby = 6;
    case Emerald = 7;
    case Brilliant = 8;
    case Prime = 9;

    public function code(): string
    {
        return match ($this) {
            self::None => 'none',

            self::Partner => 'partner',

            self::Leader => 'leader',
            self::Bronze => 'bronze',
            self::Silver => 'silver',
            self::Gold => 'gold',
            self::Platinum => 'platinum',
            self::Ruby => 'ruby',
            self::Emerald => 'emerald',
            self::Brilliant => 'brilliant',
            self::Prime => 'prime',
        };
    }

    public function name(): string
    {
        return match ($this) {
            self::None => 'Без статуса',
            self::Partner => 'Партнёр',

            self::Leader => 'Лидер',
            self::Bronze => 'Бронза',
            self::Silver => 'Серебро',
            self::Gold => 'Золото',
            self::Platinum => 'Платина',
            self::Ruby => 'Рубин',
            self::Emerald => 'Изумруд',
            self::Brilliant => 'Бриллиант',
            self::Prime => 'Прайм',
        };
    }

    public function status(): array
    {
        return [
            'code' => $this->code(),
            'name' => $this->name(),
        ];
    }
}
