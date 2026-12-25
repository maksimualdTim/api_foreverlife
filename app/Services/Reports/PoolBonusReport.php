<?php

declare(strict_types=1);

namespace App\Services\Reports;

use App\Enums\PartnerRank;
use App\Models\BonusSettlement;
use App\Models\PoolBonusFund;
use App\Services\ActivityPeriodService;
use App\Services\Telegram\TelegramTransferNotifier;
use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;

/**
 * Telegram report of the pool bonus paid by an accrual run on the 8th: the funds of every tier and a workbook of the payouts.
 */
final class PoolBonusReport
{
    public function __construct(private readonly TelegramTransferNotifier $telegram) {}

    public function send(BonusSettlement $run): void
    {
        $funds = $this->funds($run);
        $payouts = $this->payouts($run);
        $this->telegram->send($this->message($run, $funds, $payouts));
        if ($payouts->isEmpty()) {
            return;
        }
        $path = tempnam(sys_get_temp_dir(), 'foreverlife-pool-');
        if ($path === false) {
            throw new RuntimeException('Could not create a private spreadsheet.');
        }
        try {
            $this->writeWorkbook($funds, $payouts, $path);
            $this->telegram->sendDocument($path, 'pool-bonus-'.$run->period->starts_at->setTimezone(ActivityPeriodService::TIMEZONE)->format('Y-m').'.xlsx', 'Pool-бонус за '.$this->periodLabel($run));
        } finally {
            unlink($path);
        }
    }

    /** @return Collection<int, PoolBonusFund> */
    public function funds(BonusSettlement $run): Collection
    {
        return PoolBonusFund::where('bonus_settlement_id', $run->id)->orderByDesc('market')->orderBy('rank')->get();
    }

    /** @return Collection<int, object> */
    public function payouts(BonusSettlement $run): Collection
    {
        return DB::table('bonus_payouts as p')->join('users as u', 'u.id', '=', 'p.user_id')->where('p.bonus_settlement_id', $run->id)->where('p.type', 'pool')
            ->orderByDesc('p.amount')->orderBy('u.id')->get(['u.public_id', 'u.first_name', 'u.last_name', 'u.phone', 'u.market', 'p.amount', 'p.calculation'])
            ->map(function (object $row): object {
                $lines = json_decode((string) $row->calculation, true, flags: JSON_THROW_ON_ERROR)['lines'] ?? [];
                $row->tiers = array_map(fn (array $line): int => (int) $line['tier'], $lines);
                $row->status = (int) ($lines[0]['status'] ?? PartnerRank::None->value);
                $row->branches = $lines[0]['branches'] ?? [];

                return $row;
            });
    }

    /**
     * @param  Collection<int, PoolBonusFund>  $funds
     * @param  Collection<int, object>  $payouts
     */
    public function message(BonusSettlement $run, Collection $funds, Collection $payouts): string
    {
        $lines = ['🏆 Pool-бонус за '.$this->periodLabel($run)];
        foreach ($funds->groupBy(fn (PoolBonusFund $fund): string => (string) $fund->market) as $market => $marketFunds) {
            array_push($lines, '', $this->marketName((string) $market).' — товарооборот: '.$this->money($marketFunds->first()->company_pv).' PV');
            foreach ($marketFunds as $fund) {
                $lines[] = sprintf('%s (3 ветки от %s PV, %s%%): фонд %s у.е., участников %d, по %s у.е.', PartnerRank::from($fund->rank)->name(),
                    $this->money($fund->minimum_branch_pv), rtrim(rtrim((string) $fund->rate, '0'), '.'), $this->money($fund->fund), $fund->participants, $this->money($fund->share));
            }
        }
        $total = $payouts->reduce(fn (BigDecimal $sum, object $row): BigDecimal => $sum->plus($row->amount), BigDecimal::zero());
        $lines[] = '';
        $lines[] = 'Выплачено: '.$this->money($total).' у.е. | Получателей: '.$payouts->count();

        return implode("\n", $lines);
    }

    /**
     * @param  Collection<int, PoolBonusFund>  $funds
     * @param  Collection<int, object>  $payouts
     */
    public function writeWorkbook(Collection $funds, Collection $payouts, string $path): void
    {
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet();
        $sheet->setTitle('Выплаты');
        $sheet->fromArray(['Партнёр', 'ID', 'Телефон', 'Статус', 'Пулы', 'Ветка 1', 'PV ветки 1', 'Ветка 2', 'PV ветки 2', 'Ветка 3', 'PV ветки 3', 'Сумма (у.е.)', 'Страна'], null, 'A1');
        $row = 2;
        foreach ($payouts as $payout) {
            $tiers = implode(', ', array_map(fn (int $tier): string => PartnerRank::from($tier)->name(), $payout->tiers));
            foreach ([trim($payout->first_name.' '.$payout->last_name), $payout->public_id, $payout->phone, PartnerRank::tryFrom($payout->status)?->name() ?? '', $tiers] as $column => $value) {
                $sheet->setCellValueExplicit([$column + 1, $row], (string) $value, DataType::TYPE_STRING);
            }
            foreach (array_values($payout->branches) as $index => $branch) {
                $sheet->setCellValueExplicit([6 + $index * 2, $row], (string) ($branch['public_id'] ?? ''), DataType::TYPE_STRING);
                $sheet->setCellValueExplicit([7 + $index * 2, $row], (string) $branch['pv'], DataType::TYPE_NUMERIC);
            }
            $sheet->setCellValueExplicit([12, $row], (string) $payout->amount, DataType::TYPE_NUMERIC);
            $sheet->setCellValueExplicit([13, $row], $this->marketName($payout->market), DataType::TYPE_STRING);
            $row++;
        }
        $sheet->setCellValueExplicit('A'.$row, 'Итого', DataType::TYPE_STRING);
        $sheet->setCellValueExplicit('L'.$row, (string) $payouts->reduce(fn (BigDecimal $sum, object $row): BigDecimal => $sum->plus($row->amount), BigDecimal::zero()), DataType::TYPE_NUMERIC);
        $sheet->getStyle('A1:M1')->getFont()->setBold(true);
        $sheet->getStyle('A'.$row.':L'.$row)->getFont()->setBold(true);
        $sheet->getStyle('G2:L'.$row)->getNumberFormat()->setFormatCode('#,##0.00');
        $sheet->freezePane('A2');
        foreach (range('A', 'M') as $column) {
            $sheet->getColumnDimension($column)->setAutoSize(true);
        }
        $summary = $book->createSheet();
        $summary->setTitle('Фонды');
        $summary->fromArray(['Статус', 'Мин. PV каждой из 3 веток', 'Процент', 'Товарооборот (PV)', 'Фонд (у.е.)', 'Участников', 'Доля (у.е.)', 'Страна'], null, 'A1');
        $row = 2;
        foreach ($funds as $fund) {
            $summary->setCellValueExplicit('A'.$row, PartnerRank::from($fund->rank)->name(), DataType::TYPE_STRING);
            foreach (['B' => $fund->minimum_branch_pv, 'C' => $fund->rate, 'D' => $fund->company_pv, 'E' => $fund->fund, 'F' => (string) $fund->participants, 'G' => $fund->share] as $column => $value) {
                $summary->setCellValueExplicit($column.$row, (string) $value, DataType::TYPE_NUMERIC);
            }
            $summary->setCellValueExplicit('H'.$row, $this->marketName((string) $fund->market), DataType::TYPE_STRING);
            $row++;
        }
        $summary->getStyle('A1:H1')->getFont()->setBold(true);
        foreach (range('A', 'H') as $column) {
            $summary->getColumnDimension($column)->setAutoSize(true);
        }
        $book->setActiveSheetIndex(0);
        (new Xlsx($book))->save($path);
        $book->disconnectWorksheets();
    }

    private function periodLabel(BonusSettlement $run): string
    {
        $period = $run->period;

        return $period->starts_at->setTimezone(ActivityPeriodService::TIMEZONE)->format('d.m.Y').' – '.$period->ends_at->setTimezone(ActivityPeriodService::TIMEZONE)->subSecond()->format('d.m.Y');
    }

    /** Funds of both networks have an empty market. */
    private function marketName(string $market): string
    {
        return ['UZ' => 'Узбекистан', 'KZ' => 'Казахстан'][$market] ?? 'Узбекистан и Казахстан';
    }

    private function money(BigDecimal|string $amount): string
    {
        return number_format((float) (string) BigDecimal::of($amount)->toScale(2), 2, '.', ' ');
    }
}
