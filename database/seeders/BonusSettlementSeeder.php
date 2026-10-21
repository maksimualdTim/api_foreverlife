<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\BonusSettlement;
use Illuminate\Database\Seeder;

class BonusSettlementSeeder extends Seeder
{
    public function run(): void
    {
        BonusSettlement::factory()->create();
    }
}
