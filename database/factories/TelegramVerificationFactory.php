<?php

namespace Database\Factories;

use App\Enums\TelegramVerificationPurpose;
use App\Models\TelegramVerification;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<TelegramVerification>
 */
class TelegramVerificationFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'purpose' => TelegramVerificationPurpose::Registration,
            'phone' => '+998901234567',
            'locale' => 'ru',
            'token_hash' => hash('sha256', Str::random(43)),
            'expires_at' => now()->addDay(),
        ];
    }
}
