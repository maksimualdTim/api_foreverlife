<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\SendPaymeTopUpTelegramNotification;
use App\Models\LedgerAccount;
use App\Models\Notification;
use App\Models\PaymentSetting;
use App\Models\PaymeOrder;
use App\Models\User;
use App\Services\Payments\PaymentAmountCalculator;
use App\Services\Payments\PaymeTopUpService;
use App\Services\Telegram\TelegramTransferNotifier;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

final class PaymeTopUpTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.payme.login' => 'Paycom',
            'services.payme.key' => 'test-merchant-key',
            'services.payme.merchant_id' => 'test-merchant-id',
            'services.payme.checkout_url' => 'https://checkout.paycom.uz',
            'services.payme.fee_percent' => '1.5',
        ]);
    }

    public function test_top_up_quotes_from_phone_country_and_preserves_the_rate_snapshot(): void
    {
        $user = $this->partner('+7 701 123 45 67', 'UZ');

        $this->actingAs($user)
            ->getJson('/api/v1/balance/top-ups/quote?amount=29.00')
            ->assertOk()
            ->assertJsonPath('currency', 'KZT')
            ->assertJsonPath('currency_code', '398')
            ->assertJsonPath('exchange_rate', '490.0000')
            ->assertJsonPath('amount_usd', '29.00');

        app()->setLocale('uz');
        $order = app(PaymeTopUpService::class)->createOrder($user, '29.00');
        app()->setLocale('en');
        $checkoutPath = (string) parse_url(
            app(PaymeTopUpService::class)->checkoutUrl($order),
            PHP_URL_PATH,
        );
        $checkoutPayload = base64_decode(rawurldecode(ltrim($checkoutPath, '/')), true);

        $this->assertIsString($checkoutPayload);
        $this->assertStringContainsString('ac.order_id='.$order->public_id, $checkoutPayload);
        $this->assertStringContainsString('a='.$order->payment_amount_minor, $checkoutPayload);
        $this->assertStringContainsString('l=uz', $checkoutPayload);
        $this->assertStringContainsString('cr=398', $checkoutPayload);
        PaymentSetting::query()->findOrFail(1)->update(['usd_kzt_rate' => '500.0000']);

        $this->assertSame('490.000000', $order->fresh()->exchange_rate);
        $this->assertSame('29.00', $order->amount_usd);
        $this->assertSame('KZT', $order->payment_currency);
        $this->assertSame('uz', $order->locale_snapshot);
    }

    public function test_invalid_amounts_and_unsupported_phone_country_are_rejected_without_orders(): void
    {
        $user = $this->partner('+998 90 123 45 67');

        $this->actingAs($user)
            ->postJson('/api/v1/balance/top-ups', ['amount' => '0'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('amount');

        $this->actingAs($user)
            ->postJson('/api/v1/balance/top-ups', ['amount' => '-2.00'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('amount');

        $unsupportedUser = $this->partner('+1 202 555 0123');

        $this->actingAs($unsupportedUser)
            ->getJson('/api/v1/balance/top-ups/quote?amount=10.00')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('amount');

        $this->assertDatabaseCount('payme_orders', 0);
    }

    public function test_successful_payme_lifecycle_credits_usd_once_and_records_history_notifications_and_telegram_job(): void
    {
        Queue::fake([SendPaymeTopUpTelegramNotification::class]);
        $user = $this->partner('+998 90 123 45 67', 'KZ');
        $user->forceFill(['first_name' => 'Vazira', 'last_name' => 'Kuzieva'])->save();
        app()->setLocale('uz');
        $order = app(PaymeTopUpService::class)->createOrder($user, '29.00');
        app()->setLocale('en');
        $paymeId = '123456789012345678901234';
        $time = now()->getTimestampMs();

        $this->merchant('CheckPerformTransaction', [
            'amount' => $order->payment_amount_minor,
            'account' => ['order_id' => $order->public_id],
        ])->assertOk()->assertJsonPath('result.allow', true);

        $created = $this->merchant('CreateTransaction', [
            'id' => $paymeId,
            'time' => $time,
            'amount' => $order->payment_amount_minor,
            'account' => ['order_id' => $order->public_id],
        ])->assertOk()->assertJsonPath('result.state', 1);

        $localTransactionId = $created->json('result.transaction');

        $replayedCreate = $this->merchant('CreateTransaction', [
            'id' => $paymeId,
            'time' => $time,
            'amount' => $order->payment_amount_minor,
            'account' => ['order_id' => $order->public_id],
        ])->assertOk()->assertJsonPath('result.state', 1);

        $this->assertSame($localTransactionId, $replayedCreate->json('result.transaction'));

        $this->merchant('PerformTransaction', ['id' => $paymeId])
            ->assertOk()
            ->assertJsonPath('result.state', 2);

        $this->merchant('PerformTransaction', ['id' => $paymeId])
            ->assertOk()
            ->assertJsonPath('result.state', 2);

        $this->merchant('CheckTransaction', ['id' => $paymeId])
            ->assertOk()
            ->assertJsonPath('result.transaction', (string) $localTransactionId)
            ->assertJsonPath('result.state', 2);

        $this->merchant('GetStatement', [
            'from' => $time - 1,
            'to' => $time + 1,
        ])->assertOk()->assertJsonPath('result.transactions.0.id', $paymeId);

        $this->assertSame('29.00', $user->fresh()->balance);
        $this->assertDatabaseCount('ledger_transactions', 1);
        $this->assertDatabaseCount('ledger_entries', 1);
        $this->assertDatabaseHas('ledger_entries', [
            'amount' => '29.00',
            'counterparty_name' => 'Payme',
            'counterparty_tenant' => 'UZS',
        ]);
        $this->assertDatabaseHas('payme_orders', [
            'id' => $order->id,
            'status' => 'paid',
            'credited_usd' => '29.00',
        ]);
        $this->assertDatabaseHas('payme_transactions', [
            'payme_transaction_id' => $paymeId,
            'state' => 2,
        ]);
        $this->assertDatabaseCount('notifications', 1);
        $notification = Notification::query()->firstOrFail();
        $this->assertSame($user->id, $notification->user_id);
        $this->assertSame('Balans to‘ldirildi', $notification->title);
        $this->assertStringContainsString('29.00 USD', $notification->message);

        Queue::assertPushed(SendPaymeTopUpTelegramNotification::class, 1);
        Queue::assertPushed(
            SendPaymeTopUpTelegramNotification::class,
            fn (SendPaymeTopUpTelegramNotification $job): bool => $job->orderId === $order->id && $job->afterCommit === true,
        );

        $telegramMessage = sprintf(
            "💳 Оплата через Payme\n👤 Vazira Kuzieva\n📞 %s\n💸 Оплатил: %s сум\n✅ Зачислено: 29.00 USD\n🧾 Order #%d",
            $order->phone_snapshot,
            app(PaymentAmountCalculator::class)->formatMinor((int) $order->payment_amount_minor),
            $order->id,
        );
        config([
            'services.telegram.bot_token' => 'test-telegram-token',
            'services.telegram.transfers_chat_id' => '-1001234567890',
        ]);
        Http::fake(['https://api.telegram.org/bottest-telegram-token/sendMessage' => Http::response(['ok' => true])]);
        (new SendPaymeTopUpTelegramNotification($order->id))
            ->handle(app(TelegramTransferNotifier::class), app(PaymentAmountCalculator::class));

        Http::assertSent(fn (HttpRequest $request): bool => $request->url() === 'https://api.telegram.org/bottest-telegram-token/sendMessage'
            && $request['chat_id'] === '-1001234567890'
            && $request['text'] === $telegramMessage);
        Http::assertSentCount(1);

        $this->actingAs($user)
            ->getJson('/api/v1/transactions')
            ->assertOk()
            ->assertJsonPath('data.0.type', 'balance_top_up')
            ->assertJsonPath('data.0.direction', 'credit')
            ->assertJsonPath('data.0.amount', '29.00')
            ->assertJsonPath('data.0.counterparty.name', 'Payme');
    }

    public function test_invalid_amount_and_authentication_are_rejected_without_creating_transactions(): void
    {
        $user = $this->partner('+998 90 123 45 67');
        $order = app(PaymeTopUpService::class)->createOrder($user, '10.00');

        $this->merchant('CheckPerformTransaction', [
            'amount' => $order->payment_amount_minor + 1,
            'account' => ['order_id' => $order->public_id],
        ])->assertOk()->assertJsonPath('error.code', -31001);

        $this->withHeaders(['Authorization' => 'Basic '.base64_encode('Paycom:wrong-key')])
            ->postJson('/api/payme/merchant', [
                'jsonrpc' => '2.0',
                'id' => 99,
                'method' => 'CheckPerformTransaction',
                'params' => [],
            ])
            ->assertOk()
            ->assertJsonPath('error.code', -32504);

        $this->merchant('CheckTransaction', ['id' => '999999999999999999999999'])
            ->assertOk()
            ->assertJsonPath('error.code', -31003);

        $this->assertDatabaseCount('payme_transactions', 0);
        $this->assertSame('0.00', $user->fresh()->balance);
    }

    public function test_cancelled_unperformed_payment_does_not_credit_or_send_success_notifications(): void
    {
        Queue::fake([SendPaymeTopUpTelegramNotification::class]);
        $user = $this->partner('+998 90 123 45 67');
        $order = app(PaymeTopUpService::class)->createOrder($user, '12.50');
        $paymeId = '223456789012345678901234';

        $this->createPaymeTransaction($order, $paymeId);

        $this->merchant('CancelTransaction', ['id' => $paymeId, 'reason' => 3])
            ->assertOk()
            ->assertJsonPath('result.state', -1);

        $this->merchant('CancelTransaction', ['id' => $paymeId, 'reason' => 3])
            ->assertOk()
            ->assertJsonPath('result.state', -1);

        $this->assertSame('0.00', $user->fresh()->balance);
        $this->assertSame('cancelled', $order->fresh()->status);
        $this->assertDatabaseCount('ledger_transactions', 0);
        $this->assertDatabaseCount('notifications', 0);
        Queue::assertNothingPushed();
    }

    public function test_cancel_after_perform_reverses_the_usd_credit_once(): void
    {
        Queue::fake([SendPaymeTopUpTelegramNotification::class]);
        $user = $this->partner('+7 701 123 45 67');
        $order = app(PaymeTopUpService::class)->createOrder($user, '10.00');
        $paymeId = '323456789012345678901234';

        $this->createPaymeTransaction($order, $paymeId);
        $this->merchant('PerformTransaction', ['id' => $paymeId])->assertJsonPath('result.state', 2);
        $this->merchant('CancelTransaction', ['id' => $paymeId, 'reason' => 5])->assertJsonPath('result.state', -2);
        $this->merchant('CancelTransaction', ['id' => $paymeId, 'reason' => 5])->assertJsonPath('result.state', -2);

        $this->assertSame('0.00', $user->fresh()->balance);
        $this->assertSame('refunded', $order->fresh()->status);
        $this->assertDatabaseCount('ledger_transactions', 2);
        $this->assertDatabaseCount('ledger_entries', 2);
        $this->assertDatabaseHas('ledger_entries', ['amount' => '10.00']);
        $this->assertDatabaseHas('ledger_entries', ['amount' => '-10.00']);
        $this->assertDatabaseCount('notifications', 2);
        Queue::assertPushed(SendPaymeTopUpTelegramNotification::class, 1);
    }

    public function test_a_completed_top_up_cannot_be_cancelled_once_the_money_is_spent(): void
    {
        Queue::fake([SendPaymeTopUpTelegramNotification::class]);
        $user = $this->partner('+998 90 123 45 67');
        $order = app(PaymeTopUpService::class)->createOrder($user, '100.00');
        $paymeId = '823456789012345678901234';
        $this->createPaymeTransaction($order, $paymeId);
        $this->merchant('PerformTransaction', ['id' => $paymeId])->assertJsonPath('result.state', 2);
        $user->forceFill(['balance' => '99.99'])->save();

        $this->merchant('CancelTransaction', ['id' => $paymeId, 'reason' => 5])->assertOk()
            ->assertJsonPath('error.code', -31007)
            ->assertJsonPath('error.message.ru', 'Заказ выполнен. Невозможно отменить транзакцию: средства уже использованы.');

        $this->merchant('CheckTransaction', ['id' => $paymeId])->assertJsonPath('result.state', 2)->assertJsonPath('result.reason', null);
        $this->assertSame('99.99', $user->fresh()->balance);
        $this->assertSame('paid', $order->fresh()->status);
        $this->assertDatabaseCount('ledger_transactions', 1);
        $this->assertDatabaseCount('notifications', 1);
    }

    public function test_an_order_can_be_paid_only_within_an_hour(): void
    {
        $this->freezeSecond();
        $user = $this->partner('+998 90 123 45 67');
        $order = app(PaymeTopUpService::class)->createOrder($user, '5.00');
        $account = ['amount' => $order->payment_amount_minor, 'account' => ['order_id' => $order->public_id]];

        $this->travel(60)->minutes();
        $this->merchant('CheckPerformTransaction', $account)->assertJsonPath('result.allow', true);

        $this->travel(1)->seconds();
        $this->merchant('CheckPerformTransaction', $account)->assertOk()->assertJsonPath('error.code', -31008)
            ->assertJsonPath('error.message.ru', 'Срок оплаты заказа истёк. Создайте новое пополнение.');
        $this->merchant('CreateTransaction', ['id' => '923456789012345678901234', 'time' => now()->getTimestampMs(), ...$account])->assertJsonPath('error.code', -31008);
        $this->assertDatabaseCount('payme_transactions', 0);
    }

    public function test_a_payment_started_within_the_hour_can_be_completed_later(): void
    {
        Queue::fake([SendPaymeTopUpTelegramNotification::class]);
        $user = $this->partner('+998 90 123 45 67');
        $order = app(PaymeTopUpService::class)->createOrder($user, '5.00');
        $this->travel(59)->minutes();
        $this->createPaymeTransaction($order, 'a23456789012345678901234');
        $this->travel(5)->minutes();

        $this->merchant('PerformTransaction', ['id' => 'a23456789012345678901234'])->assertJsonPath('result.state', 2);
        $this->assertSame('5.00', $user->fresh()->balance);
    }

    public function test_expired_payme_transaction_is_cancelled_without_crediting_balance(): void
    {
        Queue::fake([SendPaymeTopUpTelegramNotification::class]);
        $user = $this->partner('+998 90 123 45 67');
        $order = app(PaymeTopUpService::class)->createOrder($user, '5.00');
        $paymeId = '423456789012345678901234';
        $this->createPaymeTransaction($order, $paymeId);

        $this->travel(12)->hours();

        $this->merchant('PerformTransaction', ['id' => $paymeId])
            ->assertOk()
            ->assertJsonPath('error.code', -31008);

        $this->assertDatabaseHas('payme_transactions', [
            'payme_transaction_id' => $paymeId,
            'state' => -1,
            'reason' => 4,
        ]);
        $this->assertSame('0.00', $user->fresh()->balance);
        $this->assertDatabaseCount('ledger_transactions', 0);
        $this->assertDatabaseCount('notifications', 0);
        Queue::assertNothingPushed();
    }

    public function test_replayed_create_after_timeout_marks_the_transaction_cancelled(): void
    {
        $user = $this->partner('+998 90 123 45 67');
        $order = app(PaymeTopUpService::class)->createOrder($user, '5.00');
        $paymeId = '723456789012345678901234';
        $time = now()->getTimestampMs();
        $params = [
            'id' => $paymeId,
            'time' => $time,
            'amount' => $order->payment_amount_minor,
            'account' => ['order_id' => $order->public_id],
        ];

        $this->merchant('CreateTransaction', $params)->assertJsonPath('result.state', 1);
        $this->travel(12)->hours();

        $this->merchant('CreateTransaction', $params)
            ->assertOk()
            ->assertJsonPath('error.code', -31008);

        $this->assertDatabaseHas('payme_transactions', [
            'payme_transaction_id' => $paymeId,
            'state' => -1,
            'reason' => 4,
        ]);
        $this->assertSame('0.00', $user->fresh()->balance);
        $this->assertDatabaseCount('ledger_transactions', 0);
    }

    public function test_telegram_delivery_failure_does_not_undo_committed_payment(): void
    {
        Queue::fake([SendPaymeTopUpTelegramNotification::class]);
        config([
            'services.telegram.bot_token' => 'test-telegram-token',
            'services.telegram.transfers_chat_id' => '-1001234567890',
        ]);
        Http::fake(['*' => Http::response(['ok' => false], 500)]);

        $user = $this->partner('+998 90 123 45 67');
        $order = app(PaymeTopUpService::class)->createOrder($user, '8.00');
        $paymeId = '623456789012345678901234';
        $this->createPaymeTransaction($order, $paymeId);
        $this->merchant('PerformTransaction', ['id' => $paymeId])->assertJsonPath('result.state', 2);

        $jobFailed = false;

        try {
            (new SendPaymeTopUpTelegramNotification($order->id))
                ->handle(app(TelegramTransferNotifier::class), app(PaymentAmountCalculator::class));
        } catch (\Throwable) {
            $jobFailed = true;
        }

        $this->assertTrue($jobFailed);
        $this->assertSame('8.00', $user->fresh()->balance);
        $this->assertSame('paid', $order->fresh()->status);
        $this->assertDatabaseHas('payme_transactions', [
            'payme_transaction_id' => $paymeId,
            'state' => 2,
        ]);
        $this->assertDatabaseCount('ledger_transactions', 1);
        $this->assertDatabaseCount('notifications', 1);
    }

    public function test_failure_to_create_in_app_notification_rolls_back_financial_state(): void
    {
        Queue::fake([SendPaymeTopUpTelegramNotification::class]);
        $user = $this->partner('+998 90 123 45 67');
        $order = app(PaymeTopUpService::class)->createOrder($user, '8.00');
        $paymeId = '523456789012345678901234';
        $this->createPaymeTransaction($order, $paymeId);

        Notification::creating(static function (): never {
            throw new RuntimeException('Notification persistence failed.');
        });

        try {
            $this->merchant('PerformTransaction', ['id' => $paymeId])
                ->assertOk()
                ->assertJsonPath('error.code', -32400);
        } finally {
            Notification::flushEventListeners();
        }

        $this->assertSame('0.00', $user->fresh()->balance);
        $this->assertSame('pending', $order->fresh()->status);
        $this->assertDatabaseHas('payme_transactions', [
            'payme_transaction_id' => $paymeId,
            'state' => 1,
        ]);
        $this->assertDatabaseCount('ledger_transactions', 0);
        $this->assertDatabaseCount('ledger_entries', 0);
        $this->assertDatabaseCount('notifications', 0);
        Queue::assertNothingPushed();
    }

    private function partner(string $phone, string $market = 'UZ'): User
    {
        $user = User::factory()->create(compact('phone', 'market'));
        LedgerAccount::query()->create([
            'user_id' => $user->id,
            'type' => 'user',
            'asset_code' => 'BALANCE',
        ]);

        return $user;
    }

    private function createPaymeTransaction(PaymeOrder $order, string $paymeId): void
    {
        $this->merchant('CreateTransaction', [
            'id' => $paymeId,
            'time' => now()->getTimestampMs(),
            'amount' => $order->payment_amount_minor,
            'account' => ['order_id' => $order->public_id],
        ])->assertOk()->assertJsonPath('result.state', 1);
    }

    /** @param array<string, mixed> $params */
    private function merchant(string $method, array $params)
    {
        return $this->withHeaders([
            'Authorization' => 'Basic '.base64_encode('Paycom:test-merchant-key'),
        ])->postJson('/api/payme/merchant', [
            'jsonrpc' => '2.0',
            'id' => random_int(1, 1000000),
            'method' => $method,
            'params' => $params,
        ]);
    }
}
