<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\LedgerEntry;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin LedgerEntry
 */
final class LedgerTransactionResource extends JsonResource
{
    public function toArray(
        Request $request,
    ): array {
        $amount = (string) $this->amount;

        $isDebit = str_starts_with(
            $amount,
            '-',
        );

        $counterpartyUser =
            $this->counterpartyUser;

        return [
            'id' => $this->transaction->public_id,

            'type' => $this->transaction->type,

            'subtype' => $this->transaction->subtype,

            'direction' => $isDebit
                    ? 'debit'
                    : 'credit',

            /*
             * frontend получает абсолютную сумму.
             */
            'amount' => ltrim(
                $amount,
                '+-',
            ),

            'asset' => $this->account->asset_code,
            'wallet' => $this->account->asset_code === 'GIFT_BALANCE' ? 'gift_balance' : 'regular_balance',
            'balance_before' => $this->metadata['balance_before'] ?? null,
            'balance_after' => $this->metadata['balance_after'] ?? null,

            'counterparty' => [
                'type' => $this->counterparty_type,

                'public_id' => $counterpartyUser?->public_id,

                'name' => $this->counterparty_name
                    ?? $this->userName(
                        $counterpartyUser,
                    ),
            ],

            'description' => $this->transaction->description,

            'occurred_at' => $this->occurred_at
                ->toISOString(),
        ];
    }

    private function userName(
        mixed $user,
    ): ?string {
        if ($user === null) {
            return null;
        }

        $name = trim(
            trim(
                (string) $user->last_name,
            )
            .' '.
            trim(
                (string) $user->first_name,
            ),
        );

        return $name !== ''
            ? $name
            : null;
    }
}
