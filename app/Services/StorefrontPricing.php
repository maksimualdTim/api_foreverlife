<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\PaymentSetting;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Validation\ValidationException;

final class StorefrontPricing
{
    public function rate(string $market, ?PaymentSetting $settings = null): BigDecimal
    {
        $settings ??= PaymentSetting::findOrFail(1);
        $rate = BigDecimal::of($market === 'KZ' ? $settings->usd_kzt_rate : $settings->usd_uzs_rate);
        if ($rate->isLessThanOrEqualTo('0')) {
            throw ValidationException::withMessages(['wallet' => __('commerce.rateUnavailable')]);
        }

        return $rate;
    }

    public function display(string $units, string $market, ?PaymentSetting $settings = null): string
    {
        return (string) BigDecimal::of($units)->multipliedBy($this->rate($market, $settings))->toScale(2, RoundingMode::HalfUp);
    }
}
