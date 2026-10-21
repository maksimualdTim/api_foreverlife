<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\WalletType;
use App\Models\ActivityPeriod;
use App\Models\BonusPayout;
use App\Models\User;
use App\Services\Wallet\WalletPostingService;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** @extends Factory<BonusPayout> */
class BonusPayoutFactory extends Factory
{
    public function definition(): array
    {
        return ['activity_period_id' => ActivityPeriod::factory(), 'user_id' => User::factory(), 'type' => 'cashback', 'amount' => '7.50', 'ledger_transaction_id' => fn (array $a) => DB::transaction(fn () => app(WalletPostingService::class)->post(User::findOrFail($a['user_id']), $a['type'] === 'cashback' ? WalletType::GiftBalance : WalletType::RegularBalance, $a['amount'], $a['type'].'_bonus', 'factory:'.Str::uuid()))->id, 'calculation' => []];
    }
}
