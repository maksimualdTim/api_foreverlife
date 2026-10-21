<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Package;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Package> */
class PackageFactory extends Factory
{
    public function definition(): array
    {
        return ['slug' => fake()->unique()->slug(), 'name' => 'Start', 'description' => 'Configured program package', 'program' => 'B', 'prices' => ['UZ' => '110.00', 'KZ' => '110.00'], 'pv' => '250', 'activity_periods' => 8, 'is_active' => true];
    }
}
