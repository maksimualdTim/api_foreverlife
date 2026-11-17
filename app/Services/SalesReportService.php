<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Order;
use App\Services\Telegram\TelegramTransferNotifier;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;

final class SalesReportService
{
    /** Branches always listed in a report, even on a day without their sales. */
    public const BRANCHES = ['UZ' => '🇺🇿 Узбекистан', 'KZ' => '🇰🇿 Казахстан'];

    public function __construct(private readonly TelegramTransferNotifier $telegram) {}

    /** Sends the totals of a Tashkent day or month to the transfers group, with the workbook when anything was sold. */
    public function send(string $period, CarbonImmutable $date): void
    {
        [$from, $to, $label] = $this->bounds($period, $date);
        $orders = $this->orders($from, $to);
        if ($orders->isEmpty()) {
            $this->telegram->send(sprintf("📊 Отчёт о продажах за %s\n\nПродаж %s нет.", $label, $period === 'monthly' ? 'за этот месяц' : 'за этот день'));

            return;
        }
        $this->telegram->send($this->message($orders, $label));
        $path = tempnam(sys_get_temp_dir(), 'foreverlife-sales-');
        if ($path === false) {
            throw new RuntimeException('Could not create a private spreadsheet.');
        }
        try {
            $this->writeWorkbook($orders, $path);
            $this->telegram->sendDocument($path, 'sales-'.($period === 'monthly' ? $from->format('Y-m') : $from->format('Y-m-d')).'.xlsx', 'Продажи за '.$label);
        } finally {
            unlink($path);
        }
    }

    /** @return array{CarbonImmutable, CarbonImmutable, string} UTC start (inclusive), UTC end (exclusive) and a human label */
    public function bounds(string $period, CarbonImmutable $date): array
    {
        $local = $date->setTimezone(ActivityPeriodService::TIMEZONE);

        return match ($period) {
            'daily' => [$local->startOfDay()->utc(), $local->startOfDay()->addDay()->utc(), $local->format('d.m.Y')],
            'monthly' => [$local->startOfMonth()->utc(), $local->startOfMonth()->addMonthNoOverflow()->utc(), $local->format('m.Y')],
            default => throw new RuntimeException('Unknown report period: '.$period),
        };
    }

    /** @return Collection<int, Order> */
    public function orders(CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        return Order::with('items')->whereNull('legacy_id')->where('created_at', '>=', $from)->where('created_at', '<', $to)->orderBy('created_at')->orderBy('id')->get();
    }

    /** @param Collection<int, Order> $orders */
    public function message(Collection $orders, string $label): string
    {
        $lines = ['📊 Отчёт о продажах за '.$label];
        $markets = array_unique([...array_keys(self::BRANCHES), ...$orders->pluck('market')->all()]);
        foreach ($markets as $market) {
            $branch = $orders->where('market', $market);
            $lines[] = '';
            $lines[] = (self::BRANCHES[$market] ?? $market).' ('.$market.')';
            if ($branch->isEmpty()) {
                $lines[] = 'Продаж нет';

                continue;
            }
            $currencies = $branch->groupBy('currency')->map(fn (Collection $orders, string $currency): string => $this->money($this->sum($orders, 'original_total')).' '.$currency)->implode(', ');
            array_push($lines, ...$this->totals($branch));
            $lines[] = 'В валюте: '.$currencies;
        }
        $lines[] = '';
        $lines[] = '🧮 Общий итог';
        array_push($lines, ...$this->totals($orders));

        return implode("\n", $lines);
    }

    /** @param Collection<int, Order> $orders */
    public function writeWorkbook(Collection $orders, string $path): void
    {
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet();
        $sheet->setTitle('Продажи');
        $sheet->fromArray(['Дата (Tashkent)', 'Филиал', 'Заказ', 'Покупатель', 'ID / PublicID', 'Телефон', 'Тип', 'Товар / пакет', 'SKU', 'Количество', 'Валюта',
            'Цена (валюта)', 'Сумма (валюта)', 'Цена (у.е.)', 'Сумма (у.е.)', 'Баллы за единицу', 'Баллы за строку', 'Источник оплаты', 'Способ', 'Регион'], null, 'A1');
        $row = 2;
        $products = [];
        foreach ($orders as $order) {
            $user = $order->user_snapshot;
            foreach ($order->items as $item) {
                $text = [$order->created_at->setTimezone(ActivityPeriodService::TIMEZONE)->format('d.m.Y H:i'), $order->market, $order->public_id, trim($user['first_name'].' '.$user['last_name']),
                    $user['id'].' / '.$user['public_id'], $user['phone'], $this->type($item->type), $item->name, $item->sku];
                foreach ($text as $column => $value) {
                    $sheet->setCellValueExplicit([$column + 1, $row], (string) $value, DataType::TYPE_STRING);
                }
                $sheet->setCellValueExplicit([10, $row], $item->quantity, DataType::TYPE_NUMERIC);
                $sheet->setCellValueExplicit([11, $row], $order->currency, DataType::TYPE_STRING);
                $numbers = [$item->original_price, $item->snapshot['original_line_total'] ?? (string) BigDecimal::of($item->original_price)->multipliedBy($item->quantity), $item->converted_price, $item->line_total,
                    $item->pv, (string) BigDecimal::of($item->pv)->multipliedBy($item->quantity)];
                foreach ($numbers as $column => $value) {
                    $sheet->setCellValueExplicit([$column + 12, $row], $value, DataType::TYPE_NUMERIC);
                }
                foreach ([$order->wallet === 'gift_balance' ? 'Подарочный баланс' : 'Основной баланс', $order->delivery_method === 'delivery' ? 'Доставка' : 'Самовывоз', $order->delivery_snapshot['region'] ?? ''] as $column => $value) {
                    $sheet->setCellValueExplicit([$column + 18, $row], (string) $value, DataType::TYPE_STRING);
                }
                foreach ($item->contents ?? [] as $product) {
                    $key = $order->market."\0".$product['sku']."\0".$product['name'];
                    $products[$key] = ($products[$key] ?? 0) + $product['quantity'];
                }
                $row++;
            }
        }
        $sheet->setCellValueExplicit('A'.$row, 'Итого', DataType::TYPE_STRING);
        foreach (['J' => $orders->sum(fn (Order $order): int => $order->items->sum('quantity')), 'O' => (string) $this->sum($orders, 'total'), 'Q' => (string) $this->sum($orders, 'pv')] as $column => $value) {
            $sheet->setCellValueExplicit($column.$row, $value, DataType::TYPE_NUMERIC);
        }
        $sheet->getStyle('A1:T1')->getFont()->setBold(true);
        $sheet->getStyle('A'.$row.':T'.$row)->getFont()->setBold(true);
        $sheet->getStyle('L2:Q'.$row)->getNumberFormat()->setFormatCode('#,##0.00');
        $sheet->freezePane('A2');
        $sheet->setAutoFilter('A1:T'.($row - 1));
        foreach (range('A', 'T') as $column) {
            $sheet->getColumnDimension($column)->setAutoSize(true);
        }
        ksort($products);
        $stock = $book->createSheet();
        $stock->setTitle('Физические товары');
        $stock->fromArray(['Филиал', 'Товар', 'SKU', 'Количество'], null, 'A1');
        $row = 2;
        foreach ($products as $key => $quantity) {
            [$market, $sku, $name] = explode("\0", $key);
            foreach ([$market, $name, $sku] as $column => $value) {
                $stock->setCellValueExplicit([$column + 1, $row], $value, DataType::TYPE_STRING);
            }
            $stock->setCellValueExplicit('D'.$row, $quantity, DataType::TYPE_NUMERIC);
            $row++;
        }
        $stock->getStyle('A1:D1')->getFont()->setBold(true);
        foreach (range('A', 'D') as $column) {
            $stock->getColumnDimension($column)->setAutoSize(true);
        }
        $book->setActiveSheetIndex(0);
        (new Xlsx($book))->save($path);
        $book->disconnectWorksheets();
    }

    /**
     * @param  Collection<int, Order>  $orders
     * @return list<string>
     */
    private function totals(Collection $orders): array
    {
        $gift = $this->sum($orders->where('wallet', 'gift_balance'), 'total');

        return ['Заказов: '.$orders->count().' | Покупателей: '.$orders->unique('user_id')->count(), 'Физических товаров: '.$orders->sum('product_count').' шт.',
            'Сумма: '.$this->money($this->sum($orders, 'total')).' у.е.'.($gift->isPositive() ? ' (из них подарочный баланс: '.$this->money($gift).' у.е.)' : ''),
            'Баллы: '.$this->money($this->sum($orders, 'pv'))];
    }

    /** @param Collection<int, Order> $orders */
    private function sum(Collection $orders, string $column): BigDecimal
    {
        return $orders->reduce(fn (BigDecimal $sum, Order $order): BigDecimal => $sum->plus($order->{$column}), BigDecimal::zero());
    }

    private function money(BigDecimal $amount): string
    {
        return number_format((float) (string) $amount->toScale(2), 2, '.', ' ');
    }

    private function type(string $type): string
    {
        return match ($type) {
            'package_purchase' => 'Пакет', 'package_upgrade' => 'Апгрейд пакета', default => 'Товар'
        };
    }
}
