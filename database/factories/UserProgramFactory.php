<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\User;
use App\Models\UserProgram;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<UserProgram> */
class UserProgramFactory extends Factory
{
    public function definition(): array
    {
        return ['user_id' => User::factory(), 'program' => 'A', 'activated_at' => now(),
            'expires_at' => fn (array $attributes) => CarbonImmutable::parse($attributes['activated_at'])->addMonthNoOverflow()];
    }
}
