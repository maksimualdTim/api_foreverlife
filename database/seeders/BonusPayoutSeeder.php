<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\BonusPayout;
use Illuminate\Database\Seeder;

class BonusPayoutSeeder extends Seeder
{
    public function run(): void
    {
        BonusPayout::factory()->create();
    }
}
