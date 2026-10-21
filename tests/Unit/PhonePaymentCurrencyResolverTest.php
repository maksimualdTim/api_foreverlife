<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Enums\PaymentCurrency;
use App\Services\Payments\PhonePaymentCurrencyResolver;
use App\Services\Payments\UnsupportedPaymentPhoneException;
use InvalidArgumentException;
use Tests\TestCase;

final class PhonePaymentCurrencyResolverTest extends TestCase
{
    public function test_uzbek_phone_number_resolves_to_uzs(): void
    {
        $this->assertSame(PaymentCurrency::UZS, (new PhonePaymentCurrencyResolver)->resolve('+998 90 123 45 67'));
    }

    public function test_kazakh_phone_number_resolves_to_kzt(): void
    {
        $this->assertSame(PaymentCurrency::KZT, (new PhonePaymentCurrencyResolver)->resolve('+7 701 123 45 67'));
    }

    public function test_other_valid_phone_countries_are_rejected_without_defaulting(): void
    {
        $this->expectException(UnsupportedPaymentPhoneException::class);

        (new PhonePaymentCurrencyResolver)->resolve('+1 202 555 0123');
    }

    public function test_invalid_phone_number_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new PhonePaymentCurrencyResolver)->resolve('not a phone number');
    }
}
