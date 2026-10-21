<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\ActivityPeriod;
use Illuminate\Database\Seeder;

class ActivityPeriodSeeder extends Seeder
{
    public function run(): void
    {
        ActivityPeriod::factory()->create();
    }
}
