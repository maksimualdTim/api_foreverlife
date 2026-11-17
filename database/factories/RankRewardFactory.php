<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\RankReward;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<RankReward> */
class RankRewardFactory extends Factory
{
    public function definition(): array
    {
        return ['user_id' => User::factory(), 'type' => RankReward::TYPE_TRAVEL, 'rank' => 2, 'slot' => 1, 'amount' => '500', 'awarded_at' => now()];
    }

    public function auto(int $rank = 5, string $amount = '12000'): static
    {
        return $this->state(['type' => RankReward::TYPE_AUTO, 'rank' => $rank, 'amount' => $amount]);
    }
}
