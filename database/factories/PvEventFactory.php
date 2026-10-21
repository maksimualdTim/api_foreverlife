<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\OrderItem;
use App\Models\PvEvent;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<PvEvent> */
class PvEventFactory extends Factory
{
    public function definition(): array
    {
        return ['order_item_id' => OrderItem::factory(), 'user_id' => fn (array $a) => OrderItem::findOrFail($a['order_item_id'])->order->user_id, 'activity_period_id' => fn (array $a) => OrderItem::findOrFail($a['order_item_id'])->order->activity_period_id, 'amount' => '25', 'is_upgrade' => false, 'occurred_at' => now()];
    }
}
