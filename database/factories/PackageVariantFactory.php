<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Package;
use App\Models\PackageVariant;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<PackageVariant> */
class PackageVariantFactory extends Factory
{
    public function definition(): array
    {
        return ['package_id' => Package::factory(), 'name' => 'Classic', 'is_active' => true];
    }
}
