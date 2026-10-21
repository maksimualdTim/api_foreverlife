<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\PvEvent;
use Illuminate\Database\Seeder;

class PvEventSeeder extends Seeder
{
    public function run(): void
    {
        PvEvent::factory()->create();
    }
}
