<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\UserPeriodActivity;
use Illuminate\Database\Seeder;

class UserPeriodActivitySeeder extends Seeder
{
    public function run(): void
    {
        UserPeriodActivity::factory()->create();
    }
}
