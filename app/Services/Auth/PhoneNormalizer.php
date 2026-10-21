<?php

declare(strict_types=1);

namespace App\Services\Auth;

use InvalidArgumentException;
use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberUtil;

final class PhoneNormalizer
{
    public function normalize(
        string $phone,
    ): string {
        try {
            $util =
                PhoneNumberUtil::getInstance();

            $number =
                $util->parse(
                    trim($phone),
                    'UZ',
                );

            if (
                ! $util
                    ->isValidNumber(
                        $number,
                    )
            ) {
                throw new InvalidArgumentException(
                    'Invalid phone number.',
                );
            }

            return $util->format(
                $number,
                PhoneNumberFormat::E164,
            );
        } catch (
            NumberParseException
        ) {
            throw new InvalidArgumentException(
                'Invalid phone number.',
            );
        }
    }
}
