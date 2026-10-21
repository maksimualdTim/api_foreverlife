<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

/**
 * Local-only demo administrator for previewing the redesign.
 * Sign in: +998 90 000 00 00 / password. Partners can then be viewed via impersonation.
 */
class LocalDemoSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('local')) {
            throw new RuntimeException('LocalDemoSeeder may only run in the local environment.');
        }

        User::query()->updateOrCreate(
            ['phone' => '+998900000000', 'market' => 'UZ'],
            [
                'public_id' => '1000001',
                'first_name' => 'Demo',
                'last_name' => 'Admin',
                'password' => Hash::make('password'),
                'status' => 'active',
                'role' => 'admin',
                'balance' => '0.00',
                'gift_balance' => '0.00',
                'phone_verified_at' => now(),
                'activated_at' => now(),
            ],
        );
    }
}
