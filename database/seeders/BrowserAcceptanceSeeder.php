<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\BinaryTreeNode;
use App\Models\Package;
use App\Models\PackageVariant;
use App\Models\Product;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Disposable fixtures for the Next.js browser acceptance suite (foreverlife/e2e):
 * the preview partner, an administrator, one phone with UZ and KZ partner
 * accounts and active PRO/ELITE programs. Password of every account: "password".
 */
final class BrowserAcceptanceSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('testing') || DB::connection()->getDatabaseName() !== 'foreverlife_mobile_test') {
            throw new RuntimeException('Browser acceptance fixtures require the isolated foreverlife_mobile_test database.');
        }

        $this->call([ClientPreviewSeeder::class]);

        User::where('phone', '+998900000000')->exists() || User::factory()->create([
            'phone' => '+998900000000', 'public_id' => '1000001', 'first_name' => 'Demo', 'last_name' => 'Admin', 'role' => 'admin',
        ]);

        if (! User::where('phone', '+998901112233')->exists()) {
            $uz = User::factory()->create(['phone' => '+998901112233', 'public_id' => '2000001', 'first_name' => 'Branch', 'last_name' => 'Uz', 'market' => 'UZ']);
            User::factory()->create(['phone' => '+998901112233', 'public_id' => '2000002', 'first_name' => 'Branch', 'last_name' => 'Kz', 'market' => 'KZ']);
            BinaryTreeNode::create(['user_id' => $uz->id, 'placed_at' => now()]);
        }

        $product = Product::where('slug', 'airia')->firstOrFail();

        foreach (['pro' => ['110.00', '250'], 'elite' => ['220.00', '500']] as $code => [$price, $pv]) {
            $package = Package::where('code', $code)->firstOrFail();
            $package->update(['is_active' => true, 'prices' => ['UZ' => $price, 'KZ' => $price], 'pv' => $pv, 'activity_periods' => 8]);

            if (! $package->variants()->exists()) {
                $variant = PackageVariant::factory()->create(['package_id' => $package->id, 'name' => 'Classic '.strtoupper($code)]);
                $variant->products()->attach($product->id, ['quantity' => 2]);
            }
        }
    }
}
