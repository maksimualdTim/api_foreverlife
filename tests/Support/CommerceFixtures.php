<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductRegion;
use App\Models\PvEvent;
use App\Models\Region;
use App\Models\User;
use App\Models\UserProgram;
use App\Services\ActivityPeriodService;
use App\Services\ProgramService;
use App\Services\StepVolumeService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

trait CommerceFixtures
{
    private function product(int $pv = 25, string $price = '25.00', int $stock = 10, string $market = 'uz'): Product
    {
        return Product::factory()->has(ProductRegion::factory()->state(['region' => $market, 'pv' => $pv, 'price' => $price, 'stock' => $stock]), 'regions')->create();
    }

    /** @return array<string,mixed> */
    private function checkoutData(?Region $region = null): array
    {
        DB::table('payment_settings')->where('id', 1)->update(['usd_uzs_rate' => '10000', 'usd_kzt_rate' => '1000']);

        return ['idempotency_key' => (string) Str::uuid(), 'wallet' => 'regular_balance', 'delivery_method' => 'office_pickup', 'region_id' => ($region ?? Region::factory()->create())->id];
    }

    /** @param 'B'|'C'|null $package Records the PV as a Pro (B) or Elite (C) package purchase instead of a product purchase. */
    private function pv(User $user, string $amount, bool $upgrade = false, ?string $package = null): void
    {
        $period = app(ActivityPeriodService::class)->at();
        $order = Order::factory()->create(['user_id' => $user->id, 'activity_period_id' => $period->id, 'pv' => $amount]);
        $item = OrderItem::factory()->create(['order_id' => $order->id, 'pv' => $amount, 'type' => $upgrade ? 'package_upgrade' : ($package === null ? 'product_purchase' : 'package_purchase'),
            ...($package === null ? [] : ['snapshot' => ['program' => $package, 'expires_at' => now()->addYear()->toIso8601String()]])]);
        // Mirror checkout: a small order of an inactive partner gives no PV; otherwise activate the purchased program (or the Start program) and credit upline step volume.
        if (! app(ProgramService::class)->earnsPv($user->id, [['type' => $item->type, 'line_pv' => $amount]], now())) {
            return;
        }
        $event = PvEvent::factory()->create(['user_id' => $user->id, 'order_item_id' => $item->id, 'activity_period_id' => $period->id, 'amount' => $amount, 'is_upgrade' => $upgrade, 'occurred_at' => now()]);
        DB::transaction(function () use ($user, $amount, $item, $package, $event): void {
            if ($package !== null) {
                UserProgram::create(['user_id' => $user->id, 'program' => $package, 'activated_at' => now(), 'expires_at' => now()->addYear(), 'order_item_id' => $item->id]);
            }
            app(ProgramService::class)->activateStartProgram($user, now(), $amount);
            app(StepVolumeService::class)->credit([$event]);
        });
    }
}
