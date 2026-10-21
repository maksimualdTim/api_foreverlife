<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\PaymeOrder;
use App\Services\Payments\PaymentAmountCalculator;
use App\Services\Telegram\TelegramTransferNotifier;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;

final class SendPaymeTopUpTelegramNotification implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public function __construct(public readonly int $orderId) {}

    /** @return array<int, int> */
    public function backoff(): array
    {
        return [10, 30, 120, 300];
    }

    public function handle(
        TelegramTransferNotifier $telegram,
        PaymentAmountCalculator $amounts,
    ): void {
        $order = PaymeOrder::query()->findOrFail($this->orderId);

        if ($order->status !== 'paid' || $order->credited_usd === null) {
            throw new RuntimeException('The Payme top-up is not completed.');
        }

        $name = trim($order->user_name_snapshot);

        if ($name === '') {
            $name = '—';
        }

        $currencyLabel = match ($order->payment_currency) {
            'UZS' => 'сум',
            'KZT' => '₸',
            default => $order->payment_currency,
        };

        $message = sprintf(
            "💳 Оплата через Payme\n👤 %s\n📞 %s\n💸 Оплатил: %s %s\n✅ Зачислено: %s USD\n🧾 Order #%d",
            $name,
            $order->phone_snapshot,
            $amounts->formatMinor((int) $order->payment_amount_minor),
            $currencyLabel,
            (string) $order->credited_usd,
            $order->id,
        );

        $telegram->send($message);
    }
}
