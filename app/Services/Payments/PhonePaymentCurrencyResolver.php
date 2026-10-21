<?php

namespace App\Services\Payments;

use App\Enums\PaymentCurrency;
use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberUtil;

class PhonePaymentCurrencyResolver
{
    public function resolve(string $phone): PaymentCurrency
    {
        $phoneUtil = PhoneNumberUtil::getInstance();

        try {
            $number = $phoneUtil->parse($phone);
        } catch (NumberParseException $exception) {
            throw new InvalidPaymentPhoneException('The phone number is invalid.', previous: $exception);
        }

        if (! $phoneUtil->isValidNumber($number)) {
            throw new InvalidPaymentPhoneException('The phone number is invalid.');
        }

        return match ($phoneUtil->getRegionCodeForNumber($number)) {
            'UZ' => PaymentCurrency::UZS,
            'KZ' => PaymentCurrency::KZT,
            default => throw new UnsupportedPaymentPhoneException('Top-ups are not supported for this phone country.'),
        };
    }
}
