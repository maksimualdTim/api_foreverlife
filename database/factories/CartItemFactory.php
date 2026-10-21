<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\CartItem;
use App\Models\Product;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<CartItem> */
class CartItemFactory extends Factory
{
    public function definition(): array
    {
        return ['user_id' => User::factory(), 'product_id' => Product::factory(), 'line_key' => fn (array $a) => 'product:'.$a['product_id'], 'type' => 'product_purchase', 'quantity' => 1];
    }
}
