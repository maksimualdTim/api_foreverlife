<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Order;
use App\Models\Region;
use App\Models\User;
use App\Services\ActivityPeriodService;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<Order> */
class OrderFactory extends Factory
{
    public function definition(): array
    {
        return ['public_id' => (string) Str::ulid(), 'user_id' => User::factory(), 'idempotency_key' => (string) Str::uuid(), 'request_hash' => hash('sha256', fake()->uuid()), 'type' => 'product_purchase', 'status' => 'processing', 'wallet' => 'regular_balance', 'market' => 'UZ', 'currency' => 'UZS', 'exchange_rate' => '10000', 'original_total' => '250000', 'total' => '25', 'pv' => '25', 'product_count' => 1, 'region_id' => Region::factory(), 'delivery_method' => 'office_pickup', 'delivery_snapshot' => ['country' => 'UZ', 'region' => 'Tashkent'], 'user_snapshot' => fn (array $a) => User::findOrFail($a['user_id'])->only(['id', 'public_id', 'first_name', 'last_name', 'phone', 'market']), 'activity_period_id' => fn () => app(ActivityPeriodService::class)->at()->id, 'converted_at' => now()];
    }
}
