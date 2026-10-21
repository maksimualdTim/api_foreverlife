<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'public_id' => (string) fake()->unique()->numberBetween(1000000, 99999999),
            'market' => 'UZ',
            'first_name' => fake()->firstName(),
            'last_name' => fake()->lastName(),
            'phone' => '+99890'.fake()->unique()->numerify('#######'),
            'status' => 'active',
            'role' => 'partner',
            'balance' => '0.00',
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
        ];
    }

    /**
     * Indicate that the model's phone should be unverified.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'phone_verified_at' => null,
            'status' => 'pending',
        ]);
    }
}
