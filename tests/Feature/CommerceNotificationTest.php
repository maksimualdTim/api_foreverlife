<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\ProcessOutboxEvent;
use App\Models\Order;
use App\Models\OutboxEvent;
use App\Models\Package;
use App\Models\PackageEntitlement;
use App\Models\PackageUpgradeRule;
use App\Models\PackageVariant;
use App\Models\User;
use App\Services\CartService;
use App\Services\OrderService;
use App\Services\OutboxService;
use App\Services\Telegram\TelegramOrderNotifier;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Support\CommerceFixtures;
use Tests\TestCase;

final class CommerceNotificationTest extends TestCase
{
    use CommerceFixtures;
    use DatabaseMigrations;

    public function test_order_events_wait_for_commit_and_rollback_discards_them(): void
    {
        config(['queue.default' => 'database']);
        Queue::fake([ProcessOutboxEvent::class]);
        $user = User::factory()->create(['balance' => '100']);
        $product = $this->product();
        app(CartService::class)->add($user, ['type' => 'product_purchase', 'product_id' => $product->id]);
        $data = $this->checkoutData();
        DB::beginTransaction();
        app(OrderService::class)->checkout($user, $data);
        Queue::assertNothingPushed();
        DB::rollBack();
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('outbox_events', 0);
        DB::beginTransaction();
        $order = app(OrderService::class)->checkout($user, $data);
        Queue::assertNothingPushed();
        DB::commit();
        Queue::assertPushed(ProcessOutboxEvent::class, 2);
        $this->assertDatabaseCount('orders', 1);
        $this->assertSame($order->id, Order::sole()->id);
    }

    public function test_ordinary_order_delivers_actual_totals_and_a_valid_private_xlsx_once(): void
    {
        $user = User::factory()->create(['balance' => '100']);
        $product = $this->product();
        $translations = $product->translations;
        $translations['ru']['name'] = '=HYPERLINK("https://example.invalid")';
        $product->update(['translations' => $translations]);
        app(CartService::class)->add($user, ['type' => 'product_purchase', 'product_id' => $product->id, 'quantity' => 2]);
        $order = app(OrderService::class)->checkout($user, $this->checkoutData());
        config(['services.telegram.bot_token' => 'test', 'services.telegram.transfers_chat_id' => '-123']);
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/bottest/sendMessage' => Http::response(['ok' => true]), 'https://api.telegram.org/bottest/sendDocument' => Http::response(['ok' => true])]);
        $event = OutboxEvent::where('type', 'order_created')->sole();
        app(OutboxService::class)->process($event->id);
        app(OutboxService::class)->process($event->id);
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/sendMessage') && $request['chat_id'] === '-123' && str_contains($request['text'], 'Итого списано: 50.00 у.е.') && str_contains($request['text'], 'Всего баллов: 50.00') && ! str_contains($request['text'], $product->translations['ru']['name']));
        $path = tempnam(sys_get_temp_dir(), 'foreverlife-workbook-');
        try {
            app(TelegramOrderNotifier::class)->writeWorkbook($order, $path);
            $book = IOFactory::load($path);
            $sheet = $book->getActiveSheet();
            $this->assertSame($order->public_id, $sheet->getCell('B1')->getValue());
            $this->assertSame(DataType::TYPE_STRING, $sheet->getCell('A13')->getDataType());
            $this->assertSame('=HYPERLINK("https://example.invalid")', $sheet->getCell('A13')->getValue());
            $this->assertSame(2, $sheet->getCell('C13')->getValue());
            $this->assertSame(DataType::TYPE_NUMERIC, $sheet->getCell('G13')->getDataType());
            $this->assertSame(50.0, $sheet->getCell('G14')->getValue());
            $this->assertSame(50.0, $sheet->getCell('I14')->getValue());
            $book->disconnectWorksheets();
        } finally {
            unlink($path);
        }
        $this->assertNotNull($event->fresh()->processed_at);
    }

    public function test_document_retry_does_not_resend_summary_or_repeat_financial_operations(): void
    {
        $user = User::factory()->create(['balance' => '100']);
        $product = $this->product();
        app(CartService::class)->add($user, ['type' => 'product_purchase', 'product_id' => $product->id]);
        app(OrderService::class)->checkout($user, $this->checkoutData());
        config(['services.telegram.bot_token' => 'test', 'services.telegram.transfers_chat_id' => '-123']);
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/bottest/sendMessage' => Http::response(['ok' => true]), 'https://api.telegram.org/bottest/sendDocument' => Http::sequence()->push(['ok' => false], 400)->push(['ok' => true])]);
        $event = OutboxEvent::where('type', 'order_created')->sole();
        try {
            app(OutboxService::class)->process($event->id);
            $this->fail('Document delivery should have failed.');
        } catch (RequestException) {
            $this->assertNotNull($event->fresh()->payload['message_sent_at']);
        }
        $this->travel(31)->seconds();
        app(OutboxService::class)->process($event->id);
        Http::assertSentCount(3);
        $this->assertDatabaseCount('ledger_transactions', 1);
        $this->assertDatabaseHas('product_regions', ['product_id' => $product->id, 'stock' => 9]);
        $this->assertNotNull($event->fresh()->processed_at);
    }

    public function test_package_and_upgrade_messages_use_actual_charge_pv_wallet_and_package_snapshot(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-14', 'Asia/Tashkent'));
        $user = User::factory()->create(['balance' => '1000']);
        $product = $this->product();
        $source = PackageVariant::factory()->create();
        $source->products()->attach($product, ['quantity' => 2]);
        $target = PackageVariant::factory()->for(Package::factory()->state(['program' => 'C', 'pv' => '500', 'activity_periods' => 15, 'prices' => ['UZ' => '400.00']]))->create();
        $rule = PackageUpgradeRule::factory()->create(['source_variant_id' => $source->id, 'target_variant_id' => $target->id]);
        $rule->products()->attach($product, ['quantity' => 1]);
        config(['services.telegram.bot_token' => 'test', 'services.telegram.transfers_chat_id' => '-123']);
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/bottest/sendMessage' => Http::response(['ok' => true])]);
        app(CartService::class)->add($user, ['type' => 'package_purchase', 'package_variant_id' => $source->id]);
        $order = app(OrderService::class)->checkout($user, $this->checkoutData());
        app(OutboxService::class)->process(OutboxEvent::where('type', 'order_created')->sole()->id);
        app(CartService::class)->add($user, ['type' => 'package_upgrade', 'upgrade_rule_id' => $rule->id, 'entitlement_id' => PackageEntitlement::sole()->id]);
        $upgrade = app(OrderService::class)->checkout($user, $this->checkoutData());
        app(OutboxService::class)->process(OutboxEvent::where('event_key', 'order:'.$upgrade->id)->sole()->id);
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request): bool => str_contains($request['text'], '🧾 Покупка пакета') && str_contains($request['text'], 'Итого списано: 110.00 у.е.') && str_contains($request['text'], 'Всего баллов: 250.00') && str_contains($request['text'], 'Источник оплаты: Основной баланс'));
        Http::assertSent(fn (Request $request): bool => str_contains($request['text'], '🧾 Апгрейд пакета') && str_contains($request['text'], 'Итого списано: 290.00 у.е.') && str_contains($request['text'], 'Всего баллов: 250.00') && str_contains($request['text'], 'Количество товаров: 1'));
    }
}
