<?php

declare(strict_types=1);

namespace App\Services\Wallet;

use App\Enums\WalletType;
use App\Models\LedgerAccount;
use App\Models\LedgerTransaction;
use App\Models\User;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;

final class WalletPostingService
{
    /** @param array<string, mixed> $metadata */
    public function post(User $user, WalletType $wallet, string $signedAmount, string $type, string $reference, array $metadata = []): LedgerTransaction
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('A wallet posting requires a transaction.');
        }
        $user = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
        $amount = BigDecimal::of($signedAmount)->toScale(2);
        if ($amount->isZero()) {
            throw new LogicException('Zero amounts are not ledger postings.');
        }
        $existing = LedgerTransaction::where('reference_type', $type)->where('reference_id', $reference)->first();
        if ($existing !== null) {
            if (($existing->metadata['user_id'] ?? null) !== $user->id || ($existing->metadata['wallet'] ?? null) !== $wallet->value || ($existing->metadata['amount'] ?? null) !== (string) $amount) {
                throw ValidationException::withMessages(['request_id' => __('messages.invalidRequest')]);
            }

            return $existing;
        }
        $before = BigDecimal::of($user->{$wallet->column()})->toScale(2);
        $after = $before->plus($amount);
        $legacyOpening = $type === 'legacy_import' && ($metadata['opening_balance'] ?? false) === true && $before->isZero();
        if ($amount->isNegative() && $after->isNegative() && ! $legacyOpening) {
            throw ValidationException::withMessages(['wallet' => __('messages.insufficientFunds')]);
        }
        $account = LedgerAccount::firstOrCreate(['user_id' => $user->id, 'asset_code' => $wallet->asset()], ['type' => 'user']);
        $clearing = LedgerAccount::firstOrCreate(['code' => 'commerce_clearing', 'asset_code' => $wallet->asset()], ['type' => 'system']);
        $transaction = LedgerTransaction::create(['public_id' => (string) Str::ulid(), 'type' => $type, 'subtype' => $type, 'initiated_by_user_id' => $user->id,
            'reference_type' => $type, 'reference_id' => $reference, 'occurred_at' => now(), 'metadata' => [...$metadata, 'user_id' => $user->id, 'wallet' => $wallet->value,
                'amount' => (string) $amount, 'balance_before' => (string) $before, 'balance_after' => (string) $after]]);
        foreach ([$account->id => $amount, $clearing->id => $amount->negated()] as $accountId => $value) {
            $transaction->entries()->create(['account_id' => $accountId, 'amount' => (string) $value, 'counterparty_type' => 'system', 'counterparty_name' => 'ForeverLife',
                'occurred_at' => $transaction->occurred_at, 'metadata' => ['wallet' => $wallet->value, 'balance_before' => (string) $before, 'balance_after' => (string) $after]]);
        }
        $user->forceFill([$wallet->column() => (string) $after])->save();
        if ($after->isNegative()) {
            $user->forceFill(['balance_review_required' => true])->save();
        }

        return $transaction;
    }
}
