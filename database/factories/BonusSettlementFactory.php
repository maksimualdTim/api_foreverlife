<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\ActivityPeriod;
use App\Models\BonusSettlement;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<BonusSettlement> */
class BonusSettlementFactory extends Factory
{
    public function definition(): array
    {
        return ['activity_period_id' => ActivityPeriod::factory(), 'run_at' => fn () => now()->setTimezone('Asia/Tashkent')->startOfMonth()->subMonths(fake()->unique()->numberBetween(1, 600))->utc(), 'started_at' => now()];
    }
}
