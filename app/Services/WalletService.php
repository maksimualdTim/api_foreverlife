<?php

declare(strict_types=1);

namespace App\Services;

use App\Http\Resources\LedgerTransactionResource;
use App\Models\LedgerAccount;
use App\Models\LedgerEntry;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Pagination\CursorPaginator;
use RuntimeException;

final class WalletService
{
    private const ASSET = 'BALANCE';

    public function accountFor(
        User $user,
    ): LedgerAccount {
        $account = LedgerAccount::query()
            ->where('user_id', $user->id)
            ->where('asset_code', self::ASSET)
            ->first();

        if ($account === null) {
            throw new RuntimeException(
                sprintf(
                    'Ledger account not found for user_id=%d',
                    $user->id,
                ),
            );
        }

        return $account;
    }

    public function transactions(
        User $user,
        int $perPage = 30,
    ): CursorPaginator {
        $account = $this->accountFor($user);

        return LedgerEntry::query()
            ->with([
                'transaction',
                'account',
                'counterpartyUser:id,public_id,first_name,last_name',
            ])
            ->whereIn(
                'account_id',
                LedgerAccount::where('user_id', $user->id)->whereIn('asset_code', ['BALANCE', 'GIFT_BALANCE'])->select('id'),
            )
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->cursorPaginate(
                perPage: $perPage,
                cursorName: 'cursor',
            );
    }

    public function monthlySummary(
        User $user,
    ): array {
        $account = $this->accountFor($user);

        /*
         * Границы месяца считаем по времени пользователя,
         * а в БД отправляем UTC.
         */
        $now = CarbonImmutable::now(
            'Asia/Tashkent',
        );

        $from = $now
            ->startOfMonth();

        $to = $from
            ->addMonth();

        $row = LedgerEntry::query()
            ->where(
                'account_id',
                $account->id,
            )
            ->where(
                'occurred_at',
                '>=',
                $from->utc(),
            )
            ->where(
                'occurred_at',
                '<',
                $to->utc(),
            )
            ->selectRaw(
                <<<'SQL'
                COALESCE(
                    SUM(amount)
                    FILTER (WHERE amount > 0),
                    0
                ) AS income,

                COALESCE(
                    ABS(
                        SUM(amount)
                        FILTER (WHERE amount < 0)
                    ),
                    0
                ) AS expense
                SQL,
            )
            ->first();

        return [
            'income' => $this->money(
                $row?->income,
            ),

            'expense' => $this->money(
                $row?->expense,
            ),

            'from' => $from
                ->toDateString(),

            /*
             * frontend ожидает последний день периода,
             * поэтому здесь конец текущего месяца.
             */
            'to' => $to
                ->subDay()
                ->toDateString(),
        ];
    }

    public function transactionPage(
        Request $request,
        User $user,
        int $perPage = 30,
    ): array {
        $paginator = $this->transactions(
            user: $user,
            perPage: $perPage,
        );

        return [
            'data' => LedgerTransactionResource::collection(
                collect(
                    $paginator->items(),
                ),
            )
                ->resolve($request),

            'meta' => [
                'next_cursor' => $paginator
                    ->nextCursor()
                    ?->encode(),

                'has_more' => $paginator
                    ->hasMorePages(),
            ],
        ];
    }

    private function money(
        mixed $value,
    ): string {
        return BigDecimal::of(
            (string) ($value ?? '0'),
        )
            ->toScale(
                2,
                RoundingMode::HalfUp,
            )
            ->__toString();
    }
}
