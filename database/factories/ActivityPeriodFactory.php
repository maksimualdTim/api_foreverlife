<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\ActivityPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ActivityPeriod> */
class ActivityPeriodFactory extends Factory
{
    public function definition(): array
    {
        return ['starts_at' => CarbonImmutable::parse('2026-10-08', 'Asia/Tashkent')->utc(), 'ends_at' => CarbonImmutable::parse('2026-11-08', 'Asia/Tashkent')->utc(), 'status' => 'open', 'cashback_tiers' => [['minimum' => '0', 'rate' => '30'], ['minimum' => '150', 'rate' => '40'], ['minimum' => '500.01', 'rate' => '50']]];
    }
}
