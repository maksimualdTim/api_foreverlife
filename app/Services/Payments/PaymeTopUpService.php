<?php

namespace App\Services\Payments;

use App\Jobs\SendPaymeTopUpTelegramNotification;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\LedgerTransaction;
use App\Models\Notification;
use App\Models\PaymeOrder;
use App\Models\PaymeTransaction;
use App\Models\User;
use App\Support\FrontendPaths;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class PaymeTopUpService
{
    private const STATE_CREATED = 1;

    private const STATE_COMPLETED = 2;

    private const STATE_CANCELLED = -1;

    private const STATE_CANCELLED_AFTER_COMPLETE = -2;

    private const REASON_CANCELLED_BY_TIMEOUT = 4;

    private const TRANSACTION_TIMEOUT_MS = 43_200_000;

    /** An order fixes the exchange rate, so a payment can be started only within this time. */
    public const ORDER_LIFETIME_MINUTES = 60;

    public function __construct(
        private readonly TopUpQuoteService $quotes,
        private readonly PaymentAmountCalculator $amounts,
    ) {}

    public function createOrder(User $user, string $amountUsd): PaymeOrder
    {
        $this->assertCheckoutConfigured();
        $quote = $this->quotes->quote($user, $amountUsd);

        return PaymeOrder::query()->create([
            'public_id' => (string) Str::ulid(),
            'user_id' => $user->id,
            'user_name_snapshot' => $this->userName($user),
            'phone_snapshot' => (string) $user->phone,
            'locale_snapshot' => $this->supportedLocale(app()->getLocale()),
            'amount_usd' => $quote['amount_usd'],
            'phone_region' => $quote['phone_region'],
            'payment_currency' => $quote['currency'],
            'payment_currency_numeric_code' => $quote['currency_code'],
            'exchange_rate' => $quote['exchange_rate'],
            'fee_percent' => $quote['fee_percent'],
            'target_payment_minor' => $quote['target_payment_minor'],
            'payment_amount_minor' => $quote['payment_amount_minor'],
            'fee_amount_minor' => $quote['fee_amount_minor'],
            'status' => 'pending',
        ]);
    }

    public function checkoutUrl(PaymeOrder $order): string
    {
        $this->assertCheckoutConfigured();

        $parameters = [
            'm='.rawurlencode((string) config('services.payme.merchant_id')),
            'ac.order_id='.rawurlencode($order->public_id),
            'a='.$order->payment_amount_minor,
            'l='.$this->paymeLanguage($order),
            'c='.rawurlencode(FrontendPaths::absolute(FrontendPaths::officeBalance())),
            'cr='.$order->payment_currency_numeric_code,
        ];
        $encoded = rawurlencode(base64_encode(implode(';', $parameters)));

        return rtrim((string) config('services.payme.checkout_url'), '/').'/'.$encoded;
    }

    public function checkOrder(string $publicId, int $amount): PaymeOrder
    {
        $order = PaymeOrder::query()->where('public_id', $publicId)->first();

        if ($order === null) {
            throw $this->invalidAccount('order_id');
        }

        if ($amount !== $order->payment_amount_minor) {
            throw $this->protocolError(-31001, 'The payment amount does not match the order.', 'amount');
        }

        if ($order->status !== 'pending') {
            throw $this->protocolError(-31008, 'The order is no longer available for payment.');
        }

        $this->assertNotExpired($order);

        if ($order->paymeTransactions()->where('state', self::STATE_CREATED)->exists()) {
            throw $this->protocolError(-31008, 'The order already has an active Payme transaction.');
        }

        return $order;
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array{create_time: int, transaction: string, state: int, receivers: null}
     */
    public function createTransaction(array $params): array
    {
        $paymeId = $params['id'];
        $paymeTime = $params['time'];
        $amount = $params['amount'];
        $publicId = $params['account']['order_id'];

        $now = CarbonImmutable::now('UTC');

        $result = DB::transaction(function () use ($paymeId, $paymeTime, $amount, $publicId, $now, $params): array {
            $existing = PaymeTransaction::query()
                ->where('payme_transaction_id', $paymeId)
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                if (
                    $existing->payme_time !== $paymeTime
                    || $existing->amount !== $amount
                    || $existing->order->public_id !== $publicId
                ) {
                    throw $this->protocolError(-31008, 'The Payme transaction parameters changed.');
                }

                if ($existing->state !== self::STATE_CREATED) {
                    throw $this->protocolError(-31008, 'The Payme transaction is no longer active.');
                }

                if ($now->getTimestampMs() - $existing->create_time > self::TRANSACTION_TIMEOUT_MS) {
                    $existing->forceFill([
                        'state' => self::STATE_CANCELLED,
                        'reason' => self::REASON_CANCELLED_BY_TIMEOUT,
                        'cancel_time' => $now->getTimestampMs(),
                    ])->save();

                    return ['expired' => true];
                }

                return $this->createdTransactionResponse($existing);
            }

            if ($paymeTime < $now->getTimestampMs() - self::TRANSACTION_TIMEOUT_MS || $paymeTime > $now->getTimestampMs() + 300_000) {
                throw $this->protocolError(-31050, 'The Payme transaction time is invalid or expired.', 'time');
            }

            $order = PaymeOrder::query()
                ->where('public_id', $publicId)
                ->lockForUpdate()
                ->first();

            if ($order === null) {
                throw $this->invalidAccount('order_id');
            }

            if ($amount !== $order->payment_amount_minor) {
                throw $this->protocolError(-31001, 'The payment amount does not match the order.', 'amount');
            }

            if ($order->status !== 'pending') {
                throw $this->protocolError(-31008, 'The order is no longer available for payment.');
            }

            $this->assertNotExpired($order);

            $activeTransaction = PaymeTransaction::query()
                ->where('payme_order_id', $order->id)
                ->where('state', self::STATE_CREATED)
                ->lockForUpdate()
                ->first();

            if ($activeTransaction !== null) {
                throw $this->protocolError(-31008, 'The order already has an active Payme transaction.');
            }

            $transaction = PaymeTransaction::query()->create([
                'payme_order_id' => $order->id,
                'payme_transaction_id' => $paymeId,
                'payme_time' => $paymeTime,
                'payme_time_datetime' => CarbonImmutable::createFromTimestampMs($paymeTime, 'UTC'),
                'create_time' => $now->getTimestampMs(),
                'amount' => $amount,
                'state' => self::STATE_CREATED,
                'request_data' => $params,
            ]);

            return $this->createdTransactionResponse($transaction);
        }, attempts: 3);

        if (($result['expired'] ?? false) === true) {
            throw $this->protocolError(-31008, 'The Payme transaction has expired.');
        }

        return $result;
    }

    /**
     * @return array{transaction: string, perform_time: int, state: int}
     */
    public function performTransaction(string $paymeId): array
    {
        $result = DB::transaction(function () use ($paymeId): array {
            $transaction = $this->lockedTransaction($paymeId);

            if ($transaction->state === self::STATE_COMPLETED) {
                return $this->performedTransactionResponse($transaction);
            }

            if ($transaction->state !== self::STATE_CREATED) {
                throw $this->protocolError(-31008, 'The Payme transaction cannot be performed in its current state.');
            }

            $now = CarbonImmutable::now('UTC');
            $nowMs = $now->getTimestampMs();

            if ($nowMs - $transaction->create_time > self::TRANSACTION_TIMEOUT_MS) {
                $transaction->forceFill([
                    'state' => self::STATE_CANCELLED,
                    'reason' => self::REASON_CANCELLED_BY_TIMEOUT,
                    'cancel_time' => $nowMs,
                ])->save();

                return ['expired' => true];
            }

            $order = PaymeOrder::query()->whereKey($transaction->payme_order_id)->lockForUpdate()->firstOrFail();

            if ($order->status !== 'pending') {
                throw $this->protocolError(-31008, 'The order is no longer available for payment.');
            }

            $user = User::query()->whereKey($order->user_id)->lockForUpdate()->firstOrFail();
            $ledgerAccount = LedgerAccount::query()
                ->where('user_id', $user->id)
                ->where('asset_code', 'BALANCE')
                ->lockForUpdate()
                ->first();

            if ($ledgerAccount === null) {
                throw new RuntimeException('The user balance ledger account is missing.');
            }

            $balance = BigDecimal::of((string) $user->balance)->toScale(2, RoundingMode::Unnecessary);
            $credit = BigDecimal::of((string) $order->amount_usd)->toScale(2, RoundingMode::Unnecessary);
            $ledgerTransaction = LedgerTransaction::query()->create([
                'public_id' => (string) Str::ulid(),
                'type' => 'balance_top_up',
                'subtype' => 'payme',
                'initiated_by_user_id' => $user->id,
                'description' => trans(
                    'messages.balanceTopUpDescription',
                    ['amount' => (string) $credit],
                    $this->paymentLocale($order),
                ),
                'reference_type' => 'payme_top_up',
                'reference_id' => $order->public_id,
                'metadata' => [
                    'paymentMethod' => 'Payme',
                    'amountUsd' => (string) $credit,
                    'currency' => $order->payment_currency,
                    'exchangeRate' => (string) $order->exchange_rate,
                    'targetPaymentMinor' => $order->target_payment_minor,
                    'grossPaymentMinor' => $order->payment_amount_minor,
                    'feeMinor' => $order->fee_amount_minor,
                    'feePercent' => (string) $order->fee_percent,
                    'paymeOrderId' => $order->id,
                    'userName' => $order->user_name_snapshot,
                    'userPhone' => $order->phone_snapshot,
                ],
                'occurred_at' => $now,
            ]);

            LedgerEntry::query()->create([
                'transaction_id' => $ledgerTransaction->id,
                'account_id' => $ledgerAccount->id,
                'amount' => (string) $credit,
                'counterparty_type' => 'external',
                'counterparty_name' => 'Payme',
                'counterparty_tenant' => $order->payment_currency,
                'occurred_at' => $now,
                'metadata' => [
                    'paymentCurrency' => $order->payment_currency,
                    'paymentAmountMinor' => $order->payment_amount_minor,
                    'paymeOrderId' => $order->id,
                ],
            ]);

            DB::table('users')->where('id', $user->id)->update([
                'balance' => (string) $balance->plus($credit),
                'updated_at' => $now,
            ]);

            Notification::query()->create([
                'user_id' => $user->id,
                'type' => 'balance_top_up',
                'title' => trans('messages.balanceTopUpTitle', [], $this->paymentLocale($order)),
                'message' => trans(
                    'messages.balanceTopUpMessage',
                    ['amount' => (string) $credit],
                    $this->paymentLocale($order),
                ),
                'data' => [
                    'transactionPublicId' => $ledgerTransaction->public_id,
                    'paymeOrderId' => $order->id,
                    'amount' => (string) $credit,
                    'currency' => 'USD',
                    'paymentMethod' => 'Payme',
                    'url' => '/office/balance',
                ],
                'read_at' => null,
                'created_at' => $now,
            ]);

            $performTime = $nowMs;
            $transaction->forceFill([
                'state' => self::STATE_COMPLETED,
                'perform_time' => $performTime,
            ])->save();

            $order->forceFill([
                'status' => 'paid',
                'credited_usd' => (string) $credit,
                'ledger_transaction_id' => $ledgerTransaction->id,
                'paid_at' => $now,
            ])->save();

            return [
                ...$this->performedTransactionResponse($transaction->fresh()),
                'notify' => true,
                'order_id' => $order->id,
            ];
        }, attempts: 3);

        if (($result['expired'] ?? false) === true) {
            throw $this->protocolError(-31008, 'The Payme transaction has expired.');
        }

        if (($result['notify'] ?? false) === true) {
            try {
                SendPaymeTopUpTelegramNotification::dispatch((int) $result['order_id'])->afterCommit();
            } catch (Throwable $exception) {
                Log::warning('Payme top-up committed, but Telegram notification dispatch failed.', [
                    'order_id' => $result['order_id'],
                    'exception' => $exception::class,
                ]);
            }

            unset($result['notify'], $result['order_id']);
        }

        return $result;
    }

    /**
     * @return array{transaction: string, cancel_time: int, state: int}
     */
    public function cancelTransaction(string $paymeId, int $reason): array
    {
        return DB::transaction(function () use ($paymeId, $reason): array {
            $transaction = $this->lockedTransaction($paymeId);

            if (in_array($transaction->state, [self::STATE_CANCELLED, self::STATE_CANCELLED_AFTER_COMPLETE], true)) {
                return $this->cancelledTransactionResponse($transaction);
            }

            if (! in_array($transaction->state, [self::STATE_CREATED, self::STATE_COMPLETED], true)) {
                throw $this->protocolError(-31007, 'The Payme transaction cannot be cancelled.');
            }

            $now = CarbonImmutable::now('UTC');
            $cancelTime = $now->getTimestampMs();
            $order = PaymeOrder::query()->whereKey($transaction->payme_order_id)->lockForUpdate()->firstOrFail();

            if ($transaction->state === self::STATE_COMPLETED) {
                $this->reverseTopUp($order, $now);
                $order->forceFill([
                    'status' => 'refunded',
                    'refunded_at' => $now,
                ])->save();
                $transaction->state = self::STATE_CANCELLED_AFTER_COMPLETE;
            } else {
                $transaction->state = self::STATE_CANCELLED;
                $order->forceFill(['status' => 'cancelled'])->save();
            }

            $transaction->forceFill([
                'state' => $transaction->state,
                'reason' => $reason,
                'cancel_time' => $cancelTime,
            ])->save();

            return $this->cancelledTransactionResponse($transaction);
        }, attempts: 3);
    }

    /** @return array{create_time: int, perform_time: int, cancel_time: int, transaction: string, state: int, reason: ?int} */
    public function checkTransaction(string $paymeId): array
    {
        $transaction = PaymeTransaction::query()
            ->where('payme_transaction_id', $paymeId)
            ->first();

        if ($transaction === null) {
            throw $this->transactionNotFound();
        }

        return [
            'create_time' => $transaction->create_time,
            'perform_time' => $transaction->perform_time ?? 0,
            'cancel_time' => $transaction->cancel_time ?? 0,
            'transaction' => (string) $transaction->id,
            'state' => $transaction->state,
            'reason' => $transaction->reason,
        ];
    }

    /**
     * @return array{transactions: array<int, array<string, mixed>>}
     */
    public function statement(int $from, int $to): array
    {
        if ($from >= $to) {
            throw $this->invalidAccount('from');
        }

        $transactions = PaymeTransaction::query()
            ->with('order:id,public_id')
            ->where('payme_time', '>=', $from)
            ->where('payme_time', '<=', $to)
            ->orderBy('payme_time')
            ->orderBy('id')
            ->get()
            ->map(fn (PaymeTransaction $transaction): array => [
                'id' => $transaction->payme_transaction_id,
                'time' => $transaction->payme_time,
                'amount' => $transaction->amount,
                'account' => ['order_id' => $transaction->order->public_id],
                'create_time' => $transaction->create_time,
                'perform_time' => $transaction->perform_time ?? 0,
                'cancel_time' => $transaction->cancel_time ?? 0,
                'transaction' => (string) $transaction->id,
                'state' => $transaction->state,
                'reason' => $transaction->reason,
                'receivers' => $transaction->receivers,
            ])
            ->all();

        return ['transactions' => $transactions];
    }

    private function assertNotExpired(PaymeOrder $order): void
    {
        if ($order->created_at->addMinutes(self::ORDER_LIFETIME_MINUTES)->isPast()) {
            throw $this->protocolError(-31008, [
                'ru' => 'Срок оплаты заказа истёк. Создайте новое пополнение.',
                'uz' => 'Buyurtmani to‘lash muddati tugagan. Yangi to‘ldirish yarating.',
                'en' => 'The order has expired. Create a new top-up.',
            ]);
        }
    }

    /** Takes the credited amount back; refused once the partner has spent it, so a refund never leaves a debt. */
    private function reverseTopUp(PaymeOrder $order, CarbonImmutable $now): void
    {
        $user = User::query()->whereKey($order->user_id)->lockForUpdate()->firstOrFail();
        $account = LedgerAccount::query()
            ->where('user_id', $user->id)
            ->where('asset_code', 'BALANCE')
            ->lockForUpdate()
            ->firstOrFail();
        $credit = BigDecimal::of((string) ($order->credited_usd ?? $order->amount_usd))->toScale(2, RoundingMode::Unnecessary);
        $balance = BigDecimal::of((string) $user->balance)->toScale(2, RoundingMode::Unnecessary);
        if ($balance->isLessThan($credit)) {
            throw $this->protocolError(-31007, [
                'ru' => 'Заказ выполнен. Невозможно отменить транзакцию: средства уже использованы.',
                'uz' => 'Buyurtma bajarilgan. Tranzaksiyani bekor qilib bo‘lmaydi: mablag‘ allaqachon ishlatilgan.',
                'en' => 'The order is completed. The transaction cannot be cancelled: the funds have already been used.',
            ]);
        }
        $topUpTransaction = LedgerTransaction::query()->findOrFail($order->ledger_transaction_id);
        $reversal = LedgerTransaction::query()->create([
            'public_id' => (string) Str::ulid(),
            'type' => 'adjustment',
            'subtype' => 'payme_refund',
            'initiated_by_user_id' => null,
            'description' => trans(
                'messages.balanceTopUpReversalDescription',
                ['amount' => (string) $credit],
                $this->paymentLocale($order),
            ),
            'reference_type' => 'payme_refund',
            'reference_id' => $order->public_id,
            'reversal_of_id' => $topUpTransaction->id,
            'metadata' => [
                'paymentMethod' => 'Payme',
                'paymeOrderId' => $order->id,
                'amountUsd' => (string) $credit,
            ],
            'occurred_at' => $now,
        ]);

        LedgerEntry::query()->create([
            'transaction_id' => $reversal->id,
            'account_id' => $account->id,
            'amount' => (string) $credit->negated(),
            'counterparty_type' => 'external',
            'counterparty_name' => 'Payme',
            'counterparty_tenant' => $order->payment_currency,
            'occurred_at' => $now,
            'metadata' => ['paymeOrderId' => $order->id],
        ]);

        DB::table('users')->where('id', $user->id)->update([
            'balance' => (string) $balance->minus($credit),
            'updated_at' => $now,
        ]);

        Notification::query()->create([
            'user_id' => $user->id,
            'type' => 'balance_top_up_reversed',
            'title' => trans('messages.balanceTopUpReversedTitle', [], $this->paymentLocale($order)),
            'message' => trans(
                'messages.balanceTopUpReversedMessage',
                ['amount' => (string) $credit],
                $this->paymentLocale($order),
            ),
            'data' => [
                'transactionPublicId' => $reversal->public_id,
                'paymeOrderId' => $order->id,
                'amount' => (string) $credit,
                'currency' => 'USD',
                'paymentMethod' => 'Payme',
                'url' => '/office/balance',
            ],
            'read_at' => null,
            'created_at' => $now,
        ]);
    }

    private function lockedTransaction(string $paymeId): PaymeTransaction
    {
        $reference = PaymeTransaction::query()
            ->where('payme_transaction_id', $paymeId)
            ->first();

        if ($reference === null) {
            throw $this->transactionNotFound();
        }

        PaymeOrder::query()
            ->whereKey($reference->payme_order_id)
            ->lockForUpdate()
            ->firstOrFail();

        $transaction = PaymeTransaction::query()
            ->where('payme_transaction_id', $paymeId)
            ->lockForUpdate()
            ->first();

        if ($transaction === null) {
            throw $this->transactionNotFound();
        }

        return $transaction;
    }

    /** @return array{create_time: int, transaction: string, state: int, receivers: null} */
    private function createdTransactionResponse(PaymeTransaction $transaction): array
    {
        return [
            'create_time' => $transaction->create_time,
            'transaction' => (string) $transaction->id,
            'state' => $transaction->state,
            'receivers' => $transaction->receivers,
        ];
    }

    /** @return array{transaction: string, perform_time: int, state: int} */
    private function performedTransactionResponse(PaymeTransaction $transaction): array
    {
        return [
            'transaction' => (string) $transaction->id,
            'perform_time' => $transaction->perform_time ?? 0,
            'state' => $transaction->state,
        ];
    }

    /** @return array{transaction: string, cancel_time: int, state: int} */
    private function cancelledTransactionResponse(PaymeTransaction $transaction): array
    {
        return [
            'transaction' => (string) $transaction->id,
            'cancel_time' => $transaction->cancel_time ?? 0,
            'state' => $transaction->state,
        ];
    }

    private function invalidAccount(string $data): PaymeProtocolException
    {
        return $this->protocolError(-31050, [
            'ru' => 'Неверный номер заказа.',
            'uz' => 'Buyurtma raqami noto‘g‘ri.',
            'en' => 'Invalid order reference.',
        ], $data);
    }

    private function transactionNotFound(): PaymeProtocolException
    {
        return $this->protocolError(-31003, [
            'ru' => 'Транзакция не найдена.',
            'uz' => 'Tranzaksiya topilmadi.',
            'en' => 'Transaction not found.',
        ]);
    }

    /** @param array{ru: string, uz: string, en: string}|string $message */
    private function protocolError(int $code, string|array $message, ?string $data = null): PaymeProtocolException
    {
        return new PaymeProtocolException($code, $message, $data);
    }

    private function assertCheckoutConfigured(): void
    {
        $merchantId = config('services.payme.merchant_id');
        $checkoutUrl = config('services.payme.checkout_url');

        $merchantKey = config('services.payme.key');

        if (
            ! is_string($merchantId) || $merchantId === ''
            || ! is_string($merchantKey) || $merchantKey === ''
            || ! is_string($checkoutUrl) || $checkoutUrl === ''
        ) {
            throw new RuntimeException('Payme checkout is not configured.');
        }
    }

    private function paymeLanguage(PaymeOrder $order): string
    {
        return match ($this->paymentLocale($order)) {
            'uz' => 'uz',
            default => 'ru',
        };
    }

    private function userName(User $user): string
    {
        return trim(trim((string) $user->first_name).' '.trim((string) $user->last_name));
    }

    private function paymentLocale(PaymeOrder $order): string
    {
        return $this->supportedLocale($order->locale_snapshot);
    }

    private function supportedLocale(string $locale): string
    {
        return in_array($locale, ['ru', 'uz', 'kk'], true) ? $locale : 'ru';
    }
}
