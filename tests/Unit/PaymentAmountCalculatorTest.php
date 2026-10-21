<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Payments\PaymentAmountCalculator;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

final class PaymentAmountCalculatorTest extends TestCase
{
    #[TestWith([10000, '0', 10000])]
    #[TestWith([10000, '1.5', 10153])]
    #[TestWith([1, '1.5', 2])]
    #[TestWith([9850, '1.5', 10000])]
    public function test_gross_up_uses_ceiling_without_floating_point(int $targetMinor, string $feePercent, int $expectedGross): void
    {
        $calculator = new PaymentAmountCalculator;

        $this->assertSame($expectedGross, $calculator->grossUpMinor($targetMinor, $feePercent));

        $net = BigDecimal::of($expectedGross)
            ->multipliedBy(BigDecimal::of(100)->minus($feePercent))
            ->dividedBy(100, 8, RoundingMode::Down);

        $this->assertGreaterThanOrEqual(0, $net->compareTo((string) $targetMinor));
    }

    public function test_large_amounts_stay_within_integer_money_representation(): void
    {
        $calculator = new PaymentAmountCalculator;
        $quote = $calculator->quote('1000000000.00', '12100.0000', '1.5');

        $this->assertSame(1_210_000_000_000_000, $quote['target_minor']);
        $this->assertGreaterThan($quote['target_minor'], $quote['payment_minor']);
        $this->assertSame(
            $quote['payment_minor'] - $quote['target_minor'],
            $quote['fee_minor'],
        );
    }

    public function test_quote_converts_usd_to_minor_units_then_grosses_up_payme_fee(): void
    {
        $quote = (new PaymentAmountCalculator)->quote('29.00', '12100.0000', '1.5');

        $this->assertSame(35_090_000, $quote['target_minor']);
        $this->assertSame(35_624_366, $quote['payment_minor']);
        $this->assertSame(534_366, $quote['fee_minor']);
    }
}
