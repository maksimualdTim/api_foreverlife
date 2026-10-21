<?php

namespace App\Services\Payments;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use InvalidArgumentException;

class PaymentAmountCalculator
{
    /**
     * @return array{target_minor: int, payment_minor: int, fee_minor: int}
     */
    public function quote(string $amountUsd, string $exchangeRate, string $feePercent): array
    {
        $amount = BigDecimal::of($amountUsd)->toScale(2, RoundingMode::Unnecessary);
        $rate = BigDecimal::of($exchangeRate);
        $fee = BigDecimal::of($feePercent);

        if ($amount->isLessThanOrEqualTo('0') || $rate->isLessThanOrEqualTo('0')) {
            throw new InvalidArgumentException('The amount and exchange rate must be positive.');
        }

        if ($fee->isLessThan('0') || $fee->isGreaterThanOrEqualTo('100')) {
            throw new InvalidArgumentException('The Payme fee must be between 0 and 100 percent.');
        }

        $targetMinor = $amount
            ->multipliedBy($rate)
            ->multipliedBy(100)
            ->toScale(0, RoundingMode::Ceiling)
            ->toBigInteger()
            ->toInt();

        $paymentMinor = $this->grossUpMinor($targetMinor, $feePercent);

        return [
            'target_minor' => $targetMinor,
            'payment_minor' => $paymentMinor,
            'fee_minor' => $paymentMinor - $targetMinor,
        ];
    }

    public function grossUpMinor(int $targetMinor, string $feePercent): int
    {
        if ($targetMinor <= 0) {
            throw new InvalidArgumentException('The target amount must be positive.');
        }

        $fee = BigDecimal::of($feePercent);

        if ($fee->isLessThanOrEqualTo('0')) {
            return $targetMinor;
        }

        if ($fee->isGreaterThanOrEqualTo('100')) {
            throw new InvalidArgumentException('The Payme fee must be below 100 percent.');
        }

        $gross = BigDecimal::of($targetMinor)
            ->multipliedBy(100)
            ->dividedBy(
                BigDecimal::of(100)->minus($fee),
                0,
                RoundingMode::Ceiling,
            )
            ->toBigInteger()
            ->toInt();

        return max($gross, $targetMinor);
    }

    public function formatMinor(int $amountMinor): string
    {
        $major = intdiv($amountMinor, 100);
        $minor = $amountMinor % 100;

        return number_format($major, 0, '.', ' ').'.'.str_pad((string) $minor, 2, '0', STR_PAD_LEFT);
    }
}
