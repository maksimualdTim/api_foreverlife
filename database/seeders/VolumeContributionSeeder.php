<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\VolumeContribution;
use Illuminate\Database\Seeder;

class VolumeContributionSeeder extends Seeder
{
    public function run(): void
    {
        VolumeContribution::factory()->create();
    }
}
