<?php

declare(strict_types=1);

namespace App\Services\Telegram;

use App\Models\Order;
use App\Models\OutboxEvent;
use App\Services\ActivityPeriodService;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\Http;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;

final class TelegramOrderNotifier
{
    public function __construct(private readonly TelegramTransferNotifier $telegram) {}

    public function send(Order $order, OutboxEvent $event): void
    {
        $order->loadMissing('items');
        $payload = $event->payload;
        if (! isset($payload['message_sent_at'])) {
            $this->telegram->send($this->message($order), retry: false);
            $payload['message_sent_at'] = now()->toISOString();
            $event->update(['payload' => $payload]);
        }
        if (! $order->items->contains('type', 'product_purchase') || isset($payload['document_sent_at'])) {
            return;
        }
        $path = tempnam(sys_get_temp_dir(), 'foreverlife-order-');
        if ($path === false) {
            throw new RuntimeException('Could not create a private spreadsheet.');
        }
        try {
            $this->writeWorkbook($order, $path);
            $token = (string) config('services.telegram.bot_token');
            $chat = config('services.telegram.transfers_chat_id');
            if ($token === '' || $chat === null || $chat === '') {
                throw new RuntimeException('Telegram group is not configured.');
            }
            $response = Http::connectTimeout(3)->timeout(20)->attach('document', file_get_contents($path), 'order-'.$order->public_id.'.xlsx')
                ->post('https://api.telegram.org/bot'.$token.'/sendDocument', ['chat_id' => $chat, 'caption' => 'Заказ '.$order->public_id])->throw();
            if ($response->json('ok') !== true) {
                throw new RuntimeException('Telegram rejected the spreadsheet.');
            }
            $event->update(['payload' => [...$payload, 'document_sent_at' => now()->toISOString()]]);
        } finally {
            unlink($path);
        }
    }

    public function message(Order $order): string
    {
        $order->loadMissing('items');
        $user = $order->user_snapshot;
        $heading = match ($order->type) {
            'package_purchase' => '🧾 Покупка пакета', 'package_upgrade' => '🧾 Апгрейд пакета', default => '🛒 Новый заказ ForeverLife'
        };
        $details = '';
        foreach ($order->items->whereIn('type', ['package_purchase', 'package_upgrade'])->take(3) as $item) {
            $snapshot = $item->snapshot;
            $details .= sprintf("Пакет: %s (ID пакета: %s)\nВариант: %s\n%s: %s у.е.\n", $snapshot['name'], $snapshot['package_id'], $snapshot['variant'], $item->type === 'package_upgrade' ? 'Стоимость апгрейда' : 'Стоимость', $item->line_total);
        }

        return sprintf("%s\n\nПользователь: %s %s (%s)\nID: %s | PublicID: %s\n%sНомер заказа: %s\nИсточник оплаты: %s\nИдёт в объём: %s\n\nКоличество товаров: %s\nТоварная сумма: %s у.е.\nВсего баллов: %s\nИтого списано: %s у.е.\n\nСпособ: %s\nВремя: %s",
            $heading, $user['first_name'], $user['last_name'], ltrim($user['phone'], '+'), $user['id'], $user['public_id'], $details, $order->public_id,
            $order->wallet === 'gift_balance' ? 'Подарочный баланс' : 'Основной баланс', $order->wallet === 'gift_balance' ? 'Нет' : 'Да', $order->product_count,
            $order->total, $order->pv, $order->total, $order->delivery_method === 'delivery' ? 'Доставка' : 'Самовывоз', $order->created_at->setTimezone(ActivityPeriodService::TIMEZONE)->format('H:i d/m/Y'));
    }

    public function writeWorkbook(Order $order, string $path): void
    {
        $order->loadMissing('items');
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet();
        $sheet->setTitle('Заказ');
        $rows = [['Заказ', $order->public_id], ['Покупатель', trim($order->user_snapshot['first_name'].' '.$order->user_snapshot['last_name'])],
            ['ID / PublicID', $order->user_snapshot['id'].' / '.$order->user_snapshot['public_id']], ['Телефон', $order->user_snapshot['phone']],
            ['Дата (Tashkent)', $order->created_at->setTimezone(ActivityPeriodService::TIMEZONE)->format('d.m.Y H:i')],
            ['Источник оплаты', $order->wallet === 'gift_balance' ? 'Подарочный баланс' : 'Основной баланс'],
            ['Способ', $order->delivery_method === 'delivery' ? 'Доставка' : 'Самовывоз'], ['Адрес', implode(', ', array_filter($order->delivery_snapshot))],
            ['Валюта / курс', $order->currency.' / '.$order->exchange_rate], ['Количество физических товаров', (string) $order->product_count]];
        foreach ($rows as $index => $row) {
            foreach ($row as $column => $value) {
                $sheet->setCellValueExplicit([$column + 1, $index + 1], (string) $value, DataType::TYPE_STRING);
            }
        }
        $sheet->fromArray(['Товар / пакет', 'SKU', 'Количество', 'Цена (валюта)', 'Сумма (валюта)', 'Цена (у.е.)', 'Сумма (у.е.)', 'Баллы за единицу', 'Баллы за строку'], null, 'A12');
        $rowNumber = 13;
        foreach ($order->items as $item) {
            $sheet->setCellValueExplicit('A'.$rowNumber, $item->name, DataType::TYPE_STRING);
            $sheet->setCellValueExplicit('B'.$rowNumber, $item->sku, DataType::TYPE_STRING);
            $values = [$item->quantity, $item->original_price, $item->snapshot['original_line_total'] ?? (string) BigDecimal::of($item->original_price)->multipliedBy($item->quantity), $item->converted_price, $item->line_total,
                $item->pv, (string) BigDecimal::of($item->pv)->multipliedBy($item->quantity)];
            foreach ($values as $column => $value) {
                $sheet->setCellValueExplicit([$column + 3, $rowNumber], $value, DataType::TYPE_NUMERIC);
            }
            $rowNumber++;
        }
        $sheet->setCellValueExplicit('A'.$rowNumber, 'Итого', DataType::TYPE_STRING);
        foreach (['C' => $order->items->sum('quantity'), 'E' => $order->original_total, 'G' => $order->total, 'I' => $order->pv] as $column => $value) {
            $sheet->setCellValueExplicit($column.$rowNumber, $value, DataType::TYPE_NUMERIC);
        }
        $sheet->getStyle('A12:I12')->getFont()->setBold(true);
        $sheet->getStyle('A'.$rowNumber.':I'.$rowNumber)->getFont()->setBold(true);
        $sheet->getStyle('D13:I'.$rowNumber)->getNumberFormat()->setFormatCode('#,##0.00');
        $sheet->freezePane('C13');
        foreach (range('A', 'I') as $column) {
            $sheet->getColumnDimension($column)->setAutoSize(true);
        }
        if ($order->items->contains(fn ($item): bool => $item->type !== 'product_purchase')) {
            $contents = $book->createSheet();
            $contents->setTitle('Физические товары');
            $contents->fromArray(['Товар', 'SKU', 'Количество'], null, 'A1');
            $row = 2;
            foreach ($order->items as $item) {
                foreach ($item->contents as $product) {
                    $contents->setCellValueExplicit('A'.$row, $product['name'], DataType::TYPE_STRING);
                    $contents->setCellValueExplicit('B'.$row, $product['sku'], DataType::TYPE_STRING);
                    $contents->setCellValueExplicit('C'.$row, $product['quantity'], DataType::TYPE_NUMERIC);
                    $row++;
                }
            }
        }
        (new Xlsx($book))->save($path);
        $book->disconnectWorksheets();
    }
}
