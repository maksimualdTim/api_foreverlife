<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\OutboxEvent;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<OutboxEvent> */
class OutboxEventFactory extends Factory
{
    public function definition(): array
    {
        return ['event_key' => 'test:'.Str::uuid(), 'type' => 'recalculate', 'payload' => [], 'available_at' => now()];
    }
}
