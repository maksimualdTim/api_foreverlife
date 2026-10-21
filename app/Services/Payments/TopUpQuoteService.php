<?php

namespace App\Services\Payments;

use App\Enums\PaymentCurrency;
use App\Models\PaymentSetting;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

class TopUpQuoteService
{
    public function __construct(
        private readonly PhonePaymentCurrencyResolver $currencies,
        private readonly PaymentAmountCalculator $amounts,
    ) {}

    /**
     * @return array{amount_usd: string, currency: string, currency_code: string, phone_region: string, exchange_rate: string, fee_percent: string, target_payment_minor: int, payment_amount_minor: int, fee_amount_minor: int, payment_amount: string}
     */
    public function quote(User $user, string $amountUsd): array
    {
        $amountUsd = (string) BigDecimal::of($amountUsd)->toScale(2, RoundingMode::Unnecessary);
        $currency = $this->currencies->resolve((string) $user->phone);
        $settings = PaymentSetting::query()->findOrFail(1);
        $exchangeRate = (string) $settings->{$currency->exchangeRateColumn()};
        $feePercent = (string) config('services.payme.fee_percent', '1.5');
        $amounts = $this->amounts->quote($amountUsd, $exchangeRate, $feePercent);

        return [
            'amount_usd' => $amountUsd,
            'currency' => $currency->value,
            'currency_code' => $currency->numericCode(),
            'phone_region' => $currency === PaymentCurrency::UZS ? 'UZ' : 'KZ',
            'exchange_rate' => $exchangeRate,
            'fee_percent' => $feePercent,
            'target_payment_minor' => $amounts['target_minor'],
            'payment_amount_minor' => $amounts['payment_minor'],
            'fee_amount_minor' => $amounts['fee_minor'],
            'payment_amount' => $this->amounts->formatMinor($amounts['payment_minor']),
        ];
    }
}
