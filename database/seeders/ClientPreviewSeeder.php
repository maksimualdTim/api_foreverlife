<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\WalletType;
use App\Models\BinaryTreeNode;
use App\Models\LedgerAccount;
use App\Models\Product;
use App\Models\ProductRegion;
use App\Models\Region;
use App\Models\User;
use App\Services\Wallet\WalletPostingService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Disposable fixtures for the local browser and simulator acceptance checks. */
final class ClientPreviewSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('testing') || DB::connection()->getDatabaseName() !== 'foreverlife_mobile_test') {
            throw new RuntimeException('Client previews require the isolated foreverlife_mobile_test database.');
        }
        $this->call([ProductSeeder::class]);
        $partner = User::where('phone', '+998909991111')->first();
        if ($partner === null) {
            $partner = User::factory()->create(['phone' => '+998909991111', 'public_id' => '99911111', 'first_name' => 'Preview', 'last_name' => 'Partner']);
            DB::transaction(fn () => app(WalletPostingService::class)->post($partner, WalletType::RegularBalance, '1000.00', 'preview_fixture', (string) $partner->id));
            LedgerAccount::firstOrCreate(['user_id' => $partner->id, 'asset_code' => 'GIFT_BALANCE'], ['type' => 'user']);
            BinaryTreeNode::create(['user_id' => $partner->id, 'placed_at' => now()]);
        }
        Region::firstOrCreate(['country' => 'UZ', 'name' => 'Preview Tashkent']);
        $product = Product::where('slug', 'airia')->firstOrFail();
        ProductRegion::where('product_id', $product->id)->where('region', 'uz')->update(['price' => '45.00', 'pv' => 40, 'stock' => 100]);
        DB::table('payment_settings')->where('id', 1)->update(['usd_uzs_rate' => '10000']);
    }
}
