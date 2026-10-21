<?php

namespace App\Services\Payments;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class CentralBankRatesService
{
    private const CACHE_KEY = 'central_bank.payment_reference_rates';

    /**
     * @return array{usd_uzs: string, kzt_uzs: string, usd_kzt: string, date: string}
     */
    public function currentRates(): array
    {
        return Cache::remember(self::CACHE_KEY, now()->addHours(6), function (): array {
            $response = Http::acceptJson()
                ->timeout(5)
                ->get((string) config('services.central_bank.rates_url'))
                ->throw();

            $rows = $response->json();

            if (! is_array($rows)) {
                throw new RuntimeException('The Central Bank returned an invalid rates response.');
            }

            $usd = $this->currencyRow($rows, 'USD');
            $kzt = $this->currencyRow($rows, 'KZT');
            $usdRate = $this->unitRate($usd);
            $kztRate = $this->unitRate($kzt);
            $date = (string) ($usd['Date'] ?? '');
            $kztDate = (string) ($kzt['Date'] ?? '');

            if ($date !== '' && $kztDate !== '' && $date !== $kztDate) {
                throw new RuntimeException('The Central Bank rates are from different dates.');
            }

            return [
                'usd_uzs' => (string) $usdRate->toScale(4, RoundingMode::HalfUp),
                'kzt_uzs' => (string) $kztRate->toScale(4, RoundingMode::HalfUp),
                'usd_kzt' => $this->crossRate($usdRate, $kztRate),
                'date' => $date,
            ];
        });
    }

    /**
     * Given CBU rates as UZS per Nominal currency units, calculate
     * USD/KZT = (USD Rate / USD Nominal) / (KZT Rate / KZT Nominal).
     */
    public function calculateUsdKztCrossRate(
        string $usdRate,
        string $usdNominal,
        string $kztRate,
        string $kztNominal,
    ): string {
        $usdRateValue = BigDecimal::of($usdRate);
        $usdNominalValue = BigDecimal::of($usdNominal);
        $kztRateValue = BigDecimal::of($kztRate);
        $kztNominalValue = BigDecimal::of($kztNominal);

        if (
            $usdRateValue->isLessThanOrEqualTo('0')
            || $usdNominalValue->isLessThanOrEqualTo('0')
            || $kztRateValue->isLessThanOrEqualTo('0')
            || $kztNominalValue->isLessThanOrEqualTo('0')
        ) {
            throw new RuntimeException('The Central Bank returned non-positive rate data.');
        }

        $usdUnitRate = $usdRateValue->dividedBy($usdNominalValue, 12, RoundingMode::HalfUp);
        $kztUnitRate = $kztRateValue->dividedBy($kztNominalValue, 12, RoundingMode::HalfUp);

        return $this->crossRate($usdUnitRate, $kztUnitRate);
    }

    /**
     * @param  array<int, mixed>  $rows
     * @return array<string, mixed>
     */
    private function currencyRow(array $rows, string $currency): array
    {
        foreach ($rows as $row) {
            if (is_array($row) && ($row['Ccy'] ?? null) === $currency) {
                return $row;
            }
        }

        throw new RuntimeException("The Central Bank response is missing {$currency}.");
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function unitRate(array $row): BigDecimal
    {
        $rate = $row['Rate'] ?? null;
        $nominal = $row['Nominal'] ?? null;

        if (! is_string($rate) && ! is_numeric($rate)) {
            throw new RuntimeException('The Central Bank returned an invalid exchange rate.');
        }

        if (! is_string($nominal) && ! is_numeric($nominal)) {
            throw new RuntimeException('The Central Bank returned an invalid currency nominal.');
        }

        $rateValue = BigDecimal::of((string) $rate);
        $nominalValue = BigDecimal::of((string) $nominal);

        if ($rateValue->isLessThanOrEqualTo('0') || $nominalValue->isLessThanOrEqualTo('0')) {
            throw new RuntimeException('The Central Bank returned non-positive rate data.');
        }

        return $rateValue->dividedBy($nominalValue, 12, RoundingMode::HalfUp);
    }

    private function crossRate(BigDecimal $usdUzs, BigDecimal $kztUzs): string
    {
        return (string) $usdUzs->dividedBy($kztUzs, 8, RoundingMode::HalfUp)->toScale(4, RoundingMode::HalfUp);
    }
}
