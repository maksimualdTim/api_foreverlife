<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\OutboxEvent;
use Illuminate\Database\Seeder;

class OutboxEventSeeder extends Seeder
{
    public function run(): void
    {
        OutboxEvent::factory()->create();
    }
}
