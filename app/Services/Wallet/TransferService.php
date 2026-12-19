<?php

declare(strict_types=1);

namespace App\Services\Wallet;

use App\Enums\UserStatus;
use App\Jobs\SendTransferTelegramNotification;
use App\Models\LedgerTransaction;
use App\Models\Notification;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class TransferService
{
    private const ASSET_CODE =
        'BALANCE';

    private const REFERENCE_TYPE =
        'partner_transfer';

    public function transfer(
        User $actor,
        int $recipientId,
        string $rawAmount,
        string $requestId,
    ): LedgerTransaction {
        if (! $actor->canTransferFunds()) {
            throw new AuthorizationException;
        }

        $amount = BigDecimal::of(
            $rawAmount,
        )->toScale(
            2,
            RoundingMode::Unnecessary,
        );

        if (
            $amount->isLessThanOrEqualTo(
                '0',
            )
        ) {
            throw ValidationException::withMessages([
                'amount' => __('messages.positiveAmount'),
            ]);
        }

        if ($recipientId === $actor->id) {
            throw ValidationException::withMessages([
                'recipient_id' => __('messages.selfTransfer'),
            ]);
        }

        /*
         * Быстрая проверка.
         *
         * Реальная проверка получателя повторится
         * после SELECT ... FOR UPDATE.
         */
        $recipientExists = User::query()
            ->where('id', $recipientId)
            ->where('role', 'partner')
            ->exists();

        if (! $recipientExists) {
            throw ValidationException::withMessages([
                'recipient_id' => __('messages.recipientNotFound'),
            ]);
        }

        $created = false;

        $transaction =
            DB::transaction(
                function () use (
                    $actor,
                    $recipientId,
                    $amount,
                    $requestId,
                    &$created,
                ): LedgerTransaction {
                    /*
                     * Одинаковый порядок блокировки
                     * защищает от A→B / B→A deadlock.
                     */
                    $users = User::query()
                        ->whereIn(
                            'id',
                            [
                                $actor->id,
                                $recipientId,
                            ],
                        )
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->get()
                        ->keyBy('id');

                    /** @var User|null $sender */
                    $sender = $users->get(
                        $actor->id,
                    );

                    /** @var User|null $receiver */
                    $receiver = $users->get(
                        $recipientId,
                    );

                    if (
                        $sender === null
                        || $receiver === null
                    ) {
                        throw ValidationException::withMessages([
                            'recipient_id' => __('messages.recipientNotFound'),
                        ]);
                    }

                    /*
                     * Повтор того же HTTP request.
                     */
                    $existing =
                        LedgerTransaction::query()
                            ->where(
                                'reference_type',
                                self::REFERENCE_TYPE,
                            )
                            ->where(
                                'reference_id',
                                $requestId,
                            )
                            ->first();

                    if ($existing !== null) {
                        /*
                         * Не позволяем использовать
                         * чужой request_id.
                         */
                        if (
                            $existing
                                ->initiated_by_user_id
                            !== $sender->id
                            || ($existing->metadata['recipient']['id'] ?? null) !== $recipientId
                            || ($existing->metadata['amount'] ?? null) !== (string) $amount
                        ) {
                            throw ValidationException::withMessages([
                                'request_id' => __('messages.invalidRequest'),
                            ]);
                        }

                        return $existing;
                    }

                    $this->validateUser(
                        $sender,
                        sender: true,
                    );

                    $this->validateUser(
                        $receiver,
                        sender: false,
                    );

                    /*
                     * Переводы только между номерами
                     * одной страны (UZ ↔ UZ, KZ ↔ KZ).
                     * Администратор отправляет в обе страны.
                     */
                    if (
                        $sender->isPartner()
                        && $sender->shoppingMarket()
                        !== $receiver->shoppingMarket()
                    ) {
                        throw ValidationException::withMessages([
                            'recipient_id' => __('messages.crossCountryTransfer'),
                        ]);
                    }

                    $senderBalance =
                        BigDecimal::of(
                            (string)
                            $sender->balance,
                        )->toScale(
                            2,
                            RoundingMode::HalfUp,
                        );

                    if (
                        $senderBalance
                            ->isLessThan(
                                $amount,
                            )
                    ) {
                        throw ValidationException::withMessages([
                            'amount' => __('messages.insufficientFunds'),
                        ]);
                    }

                    $receiverBalance =
                        BigDecimal::of(
                            (string)
                            $receiver->balance,
                        )->toScale(
                            2,
                            RoundingMode::HalfUp,
                        );

                    $accounts =
                        DB::table(
                            'ledger_accounts',
                        )
                            ->where(
                                'type',
                                'user',
                            )
                            ->where(
                                'asset_code',
                                self::ASSET_CODE,
                            )
                            ->whereIn(
                                'user_id',
                                [
                                    $sender->id,
                                    $receiver->id,
                                ],
                            )
                            ->get([
                                'id',
                                'user_id',
                            ])
                            ->keyBy(
                                'user_id',
                            );

                    $senderAccount =
                        $accounts->get(
                            $sender->id,
                        );

                    $receiverAccount =
                        $accounts->get(
                            $receiver->id,
                        );

                    if (
                        $senderAccount === null
                        || $receiverAccount === null
                    ) {
                        throw new RuntimeException(
                            'Ledger account not found.',
                        );
                    }

                    $now = now();

                    $transaction =
                        LedgerTransaction::query()
                            ->create([
                                'public_id' => (string)
                                    Str::ulid(),

                                'type' => 'transfer',

                                'subtype' => 'partner_transfer',

                                'initiated_by_user_id' => $sender->id,

                                'description' => null,

                                'reference_type' => self::REFERENCE_TYPE,

                                'reference_id' => $requestId,

                                'reversal_of_id' => null,

                                /*
                                 * Snapshot нужен для
                                 * Telegram/audit.
                                 */
                                'metadata' => [
                                    'sender' => [
                                        'id' => $sender->id,

                                        'public_id' => $sender->public_id,

                                        'name' => $this->name(
                                            $sender,
                                        ),

                                        'phone' => $sender->phone,

                                        'market' => $sender->market,
                                    ],

                                    'recipient' => [
                                        'id' => $receiver->id,

                                        'public_id' => $receiver->public_id,

                                        'name' => $this->name(
                                            $receiver,
                                        ),

                                        'phone' => $receiver->phone,

                                        'market' => $receiver->market,
                                    ],

                                    'amount' => (string) $amount,
                                ],

                                'occurred_at' => $now,

                                'created_at' => $now,
                            ]);

                    DB::table(
                        'ledger_entries',
                    )->insert([
                        [
                            'transaction_id' => $transaction->id,

                            'account_id' => $senderAccount->id,

                            'amount' => (string)
                                $amount
                                    ->negated(),

                            'counterparty_type' => 'user',

                            'counterparty_user_id' => $receiver->id,

                            'counterparty_name' => $this->name(
                                $receiver,
                            ),

                            'counterparty_tenant' => $receiver->market,

                            'occurred_at' => $now,

                            'metadata' => null,

                            'created_at' => $now,
                        ],

                        [
                            'transaction_id' => $transaction->id,

                            'account_id' => $receiverAccount->id,

                            'amount' => (string) $amount,

                            'counterparty_type' => 'user',

                            'counterparty_user_id' => $sender->id,

                            'counterparty_name' => $this->name(
                                $sender,
                            ),

                            'counterparty_tenant' => $sender->market,

                            'occurred_at' => $now,

                            'metadata' => null,

                            'created_at' => $now,
                        ],
                    ]);

                    /*
                     * Balance projection.
                     */
                    DB::table('users')
                        ->where(
                            'id',
                            $sender->id,
                        )
                        ->update([
                            'balance' => (string)
                                $senderBalance
                                    ->minus(
                                        $amount,
                                    ),

                            'updated_at' => $now,
                        ]);

                    DB::table('users')
                        ->where(
                            'id',
                            $receiver->id,
                        )
                        ->update([
                            'balance' => (string)
                                $receiverBalance
                                    ->plus(
                                        $amount,
                                    ),

                            'updated_at' => $now,
                        ]);

                    /*
                     * Уведомление получателя является
                     * частью той же DB transaction.
                     */
                    Notification::query()
                        ->create([
                            'user_id' => $receiver->id,

                            'type' => 'funds_received',

                            'title' => 'Получен перевод',

                            'message' => sprintf(
                                '%s отправил(а) вам %s у.е.',
                                $this->name(
                                    $sender,
                                ),
                                $amount,
                            ),

                            'data' => [
                                'transactionPublicId' => $transaction
                                    ->public_id,

                                'sender' => [
                                    'id' => $sender->id,

                                    'publicId' => $sender
                                        ->public_id,

                                    'name' => $this->name(
                                        $sender,
                                    ),

                                    'market' => $sender->market,
                                ],

                                'amount' => (string) $amount,

                                'url' => '/office/balance',
                            ],

                            'read_at' => null,

                            'created_at' => $now,
                        ]);

                    $created = true;

                    return $transaction;
                },
                attempts: 3,
            );

        /*
         * Только для реально новой операции.
         *
         * Повторный request с тем же UUID
         * второй Telegram message не создаст.
         */
        if ($created) {
            SendTransferTelegramNotification::dispatch(
                $transaction->id,
            )->afterCommit();
        }

        return $transaction;
    }

    private function validateUser(
        User $user,
        bool $sender,
    ): void {
        if ($sender ? ! $user->canTransferFunds() : ! $user->isPartner()) {
            throw ValidationException::withMessages([
                $sender
                    ? 'amount'
                    : 'recipient_id' => $sender
                        ? __('messages.partnerOnly')
                        : __('messages.recipientUnavailable'),
            ]);
        }

        if (
            $user->status
            !== UserStatus::Active
        ) {
            throw ValidationException::withMessages([
                $sender
                    ? 'amount'
                    : 'recipient_id' => $sender
                        ? __('messages.accountUnavailable')
                        : __('messages.recipientUnavailable'),
            ]);
        }
    }

    private function name(
        User $user,
    ): string {
        return trim(
            trim(
                (string)
                $user->first_name,
            )
            .' '.
            trim(
                (string)
                $user->last_name,
            ),
        );
    }
}
