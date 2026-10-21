<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\PackageUpgradeRule;
use Illuminate\Database\Seeder;

class PackageUpgradeRuleSeeder extends Seeder
{
    public function run(): void
    {
        PackageUpgradeRule::factory()->create();
    }
}
