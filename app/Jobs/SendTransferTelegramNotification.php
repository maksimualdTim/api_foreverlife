<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\LedgerTransaction;
use App\Services\Telegram\TelegramTransferNotifier;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;

final class SendTransferTelegramNotification implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public function __construct(
        public readonly int $transactionId,
    ) {}

    public function backoff(): array
    {
        return [
            10,
            30,
            120,
            300,
        ];
    }

    public function handle(
        TelegramTransferNotifier $telegram,
    ): void {
        $transaction =
            LedgerTransaction::query()
                ->findOrFail(
                    $this->transactionId,
                );

        $metadata =
            $transaction->metadata;

        if (
            ! is_array($metadata)
            || ! isset(
                $metadata['sender'],
                $metadata['recipient'],
                $metadata['amount'],
            )
        ) {
            throw new RuntimeException(
                'Transfer metadata is incomplete.',
            );
        }

        $sender =
            $metadata['sender'];

        $recipient =
            $metadata['recipient'];

        $time =
            CarbonImmutable::parse(
                $transaction->occurred_at,
            )
                ->setTimezone(
                    'Asia/Tashkent',
                )
                ->format(
                    'd.m.Y \в H:i',
                );

        $message = sprintf(
            "💸 Перевод средств\n".
            "От: %s (%s) (%s)\n".
            "ID:%s | KEY:%s\n".
            "Кому: %s (%s) (%s)\n".
            "ID:%s | KEY:%s\n".
            "Сумма: %sу.е.\n".
            'Время: %s',
            $sender['name'],
            $this->phone(
                $sender['phone']
                ?? null,
            ),
            $sender['market'],
            $sender['id'],
            $sender['public_id'],
            $recipient['name'],
            $this->phone(
                $recipient['phone']
                ?? null,
            ),
            $recipient['market'],
            $recipient['id'],
            $recipient['public_id'],
            $metadata['amount'],
            $time,
        );

        $telegram->send(
            $message,
        );
    }

    private function phone(
        mixed $phone,
    ): string {
        $phone = trim(
            (string) $phone,
        );

        if ($phone === '') {
            return '—';
        }

        return ltrim(
            $phone,
            '+',
        );
    }
}
