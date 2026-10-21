<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Region;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Region> */
class RegionFactory extends Factory
{
    public function definition(): array
    {
        return ['country' => 'UZ', 'name' => fake()->unique()->city()];
    }
}
