<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\User;
use App\Models\UserPeriodActivity;
use App\Services\ActivityPeriodService;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<UserPeriodActivity> */
class UserPeriodActivityFactory extends Factory
{
    public function definition(): array
    {
        return ['user_id' => User::factory(), 'activity_period_id' => fn () => app(ActivityPeriodService::class)->at()->id, 'is_active' => false, 'program' => 'A', 'recalculated_at' => now()];
    }
}
