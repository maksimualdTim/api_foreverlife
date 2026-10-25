<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use App\Services\SalesReportService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

final class SalesReportTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.telegram.bot_token' => 'test', 'services.telegram.transfers_chat_id' => '-123']);
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/bottest/sendMessage' => Http::response(['ok' => true]), 'https://api.telegram.org/bottest/sendDocument' => Http::response(['ok' => true])]);
    }

    public function test_daily_report_sends_branch_and_common_totals_with_workbook_for_the_previous_tashkent_day(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-25 00:00:30', 'Asia/Tashkent'));
        $uz = User::factory()->create();
        $kz = User::factory()->create(['market' => 'KZ', 'phone' => '+77010000001']);
        $this->order($uz, '2026-10-24 00:10', 'UZ', '30.00', 2, contents: [['name' => 'Чай', 'sku' => 'TEA', 'quantity' => 2]]);
        $this->order($uz, '2026-10-24 23:59:59', 'UZ', '20.00', 1, 'gift_balance', [['name' => 'Чай', 'sku' => 'TEA', 'quantity' => 1]]);
        $this->order($kz, '2026-10-24 12:00', 'KZ', '15.50', 1, contents: [['name' => 'Мёд', 'sku' => 'HONEY', 'quantity' => 1]]);
        $this->order($uz, '2026-10-23 23:59', 'UZ', '99.00', 1);
        $this->order($uz, '2026-10-25 00:00', 'UZ', '99.00', 1);

        $this->artisan('reports:sales')->assertSuccessful();

        Http::assertSentCount(2);
        Http::assertSent(function (Request $request): bool {
            if (! str_ends_with($request->url(), '/sendMessage')) {
                return false;
            }
            $text = $request['text'];

            return $request['chat_id'] === '-123' && str_contains($text, 'Отчёт о продажах за 24.10.2026')
                && str_contains($text, "Узбекистан (UZ)\nЗаказов: 2 | Покупателей: 1\nФизических товаров: 3 шт.\nСумма: 50.00 у.е. (из них подарочный баланс: 20.00 у.е.)")
                && str_contains($text, "Казахстан (KZ)\nЗаказов: 1 | Покупателей: 1\nФизических товаров: 1 шт.\nСумма: 15.50 у.е.")
                && str_contains($text, "Общий итог\nЗаказов: 3 | Покупателей: 2\nФизических товаров: 4 шт.\nСумма: 65.50 у.е.") && ! str_contains($text, '99.00');
        });
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/sendDocument') && $request->isMultipart());
    }

    public function test_workbook_lists_every_sold_line_and_physical_products_per_branch(): void
    {
        $user = User::factory()->create();
        $this->order($user, '2026-10-24 10:00', 'UZ', '30.00', 2, contents: [['name' => 'Чай', 'sku' => 'TEA', 'quantity' => 2]]);
        $this->order($user, '2026-10-24 11:00', 'UZ', '20.00', 1, contents: [['name' => 'Чай', 'sku' => 'TEA', 'quantity' => 1]]);
        $reports = app(SalesReportService::class);
        [$from, $to] = $reports->bounds('daily', CarbonImmutable::parse('2026-10-24', 'Asia/Tashkent'));
        $path = tempnam(sys_get_temp_dir(), 'foreverlife-sales-test-');
        try {
            $reports->writeWorkbook($reports->orders($from, $to), $path);
            $book = IOFactory::load($path);
            $sales = $book->getSheetByName('Продажи');
            $this->assertSame('24.10.2026 10:00', $sales->getCell('A2')->getValue());
            $this->assertSame('UZ', $sales->getCell('B2')->getValue());
            $this->assertSame(2, $sales->getCell('J2')->getValue());
            $this->assertSame('Итого', $sales->getCell('A4')->getValue());
            $this->assertSame(50.0, $sales->getCell('O4')->getValue());
            $products = $book->getSheetByName('Физические товары');
            $this->assertSame('TEA', $products->getCell('C2')->getValue());
            $this->assertSame(3, $products->getCell('D2')->getValue());
            $book->disconnectWorksheets();
        } finally {
            unlink($path);
        }
    }

    public function test_day_without_sales_sends_only_a_message(): void
    {
        $this->artisan('reports:sales', ['--date' => '2026-10-24'])->assertSuccessful();

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => str_contains($request['text'], "Отчёт о продажах за 24.10.2026\n\nПродаж за этот день нет."));
    }

    public function test_monthly_report_covers_the_whole_previous_month(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-01 00:05', 'Asia/Tashkent'));
        $user = User::factory()->create();
        $this->order($user, '2026-10-01 00:00', 'UZ', '10.00', 1);
        $this->order($user, '2026-10-31 23:59', 'UZ', '5.00', 1);
        $this->order($user, '2026-11-01 00:01', 'UZ', '99.00', 1);

        $this->artisan('reports:sales', ['period' => 'monthly'])->assertSuccessful();

        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/sendMessage') && str_contains($request['text'], 'за 10.2026') && str_contains($request['text'], "Общий итог\nЗаказов: 2"));
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/sendDocument'));
    }

    public function test_invalid_input_is_rejected_without_sending(): void
    {
        $this->artisan('reports:sales', ['period' => 'weekly'])->assertFailed();
        $this->artisan('reports:sales', ['--date' => '2026-02-30'])->assertFailed();

        Http::assertNothingSent();
    }

    /** @param list<array{name: string, sku: string, quantity: int}> $contents */
    private function order(User $user, string $tashkentTime, string $market, string $total, int $productCount, string $wallet = 'regular_balance', array $contents = []): Order
    {
        $order = Order::factory()->create(['user_id' => $user->id, 'market' => $market, 'currency' => $market === 'KZ' ? 'KZT' : 'UZS', 'total' => $total, 'pv' => $total,
            'wallet' => $wallet, 'product_count' => $productCount, 'created_at' => CarbonImmutable::parse($tashkentTime, 'Asia/Tashkent')->utc()]);
        OrderItem::factory()->create(['order_id' => $order->id, 'quantity' => $productCount, 'converted_price' => $total, 'line_total' => $total, 'pv' => '1', 'contents' => $contents]);

        return $order;
    }
}
