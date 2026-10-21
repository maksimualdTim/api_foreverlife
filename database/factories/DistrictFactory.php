<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\District;
use App\Models\Region;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<District> */
class DistrictFactory extends Factory
{
    public function definition(): array
    {
        return ['region_id' => Region::factory(), 'country' => fn (array $a) => Region::findOrFail($a['region_id'])->country, 'name' => fake()->unique()->city()];
    }
}
