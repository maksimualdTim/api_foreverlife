<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Package;
use App\Models\PackageUpgradeRule;
use App\Models\PackageVariant;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<PackageUpgradeRule> */
class PackageUpgradeRuleFactory extends Factory
{
    public function definition(): array
    {
        return ['source_variant_id' => PackageVariant::factory(), 'target_variant_id' => PackageVariant::factory()->for(Package::factory()->state(['program' => 'C', 'pv' => '500', 'activity_periods' => 15, 'prices' => ['UZ' => '4000000', 'KZ' => '400000']])), 'market' => 'UZ', 'is_active' => true];
    }
}
