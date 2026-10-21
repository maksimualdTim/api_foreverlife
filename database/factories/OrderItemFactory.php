<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<OrderItem> */
class OrderItemFactory extends Factory
{
    public function definition(): array
    {
        return ['order_id' => Order::factory(), 'type' => 'product_purchase', 'product_id' => Product::factory(), 'name' => 'Test product', 'sku' => 'TEST', 'quantity' => 1, 'original_price' => '250000', 'converted_price' => '25', 'line_total' => '25', 'pv' => '25', 'snapshot' => [], 'contents' => []];
    }
}
