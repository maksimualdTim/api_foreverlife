<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Payments\CentralBankRatesService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

final class CentralBankRatesServiceTest extends TestCase
{
    public function test_usd_kzt_cross_rate_uses_cbu_uzs_per_nominal_units(): void
    {
        $service = new CentralBankRatesService;

        $this->assertSame(
            '1200.0000',
            $service->calculateUsdKztCrossRate('24000', '2', '30', '3'),
        );
    }

    public function test_current_rates_extract_usd_and_kzt_and_calculate_the_reference_cross_rate(): void
    {
        Cache::flush();
        Http::fake([
            '*' => Http::response([
                ['Ccy' => 'USD', 'Nominal' => '1', 'Rate' => '11809.19', 'Date' => '08.10.2026'],
                ['Ccy' => 'KZT', 'Nominal' => '1', 'Rate' => '26.38', 'Date' => '08.10.2026'],
            ]),
        ]);

        $rates = app(CentralBankRatesService::class)->currentRates();

        $this->assertSame('11809.1900', $rates['usd_uzs']);
        $this->assertSame('26.3800', $rates['kzt_uzs']);
        $this->assertSame('447.6569', $rates['usd_kzt']);
        $this->assertSame('08.10.2026', $rates['date']);
        Http::assertSentCount(1);
    }

    public function test_non_positive_cbu_nominals_are_rejected(): void
    {
        $this->expectException(RuntimeException::class);

        (new CentralBankRatesService)->calculateUsdKztCrossRate('12000', '1', '26', '0.00');
    }
}
