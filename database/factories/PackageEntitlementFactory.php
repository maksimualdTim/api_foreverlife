<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\ActivityPeriod;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PackageEntitlement;
use App\Models\PackageVariant;
use App\Models\User;
use App\Services\ActivityPeriodService;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<PackageEntitlement> */
class PackageEntitlementFactory extends Factory
{
    public function definition(): array
    {
        return ['user_id' => User::factory(), 'package_variant_id' => PackageVariant::factory(), 'start_period_id' => fn () => app(ActivityPeriodService::class)->at()->id, 'order_item_id' => fn (array $a) => OrderItem::factory()->for(Order::factory()->state(['user_id' => $a['user_id'], 'activity_period_id' => $a['start_period_id']]))->create(['type' => 'package_purchase', 'package_variant_id' => $a['package_variant_id'], 'snapshot' => ['program' => 'B', 'pv' => '250', 'expires_at' => app(ActivityPeriodService::class)->expiration(ActivityPeriod::findOrFail($a['start_period_id']), 8)->toISOString()]])->id, 'program' => 'B', 'activity_periods' => 8, 'expires_at' => fn (array $a) => app(ActivityPeriodService::class)->expiration(ActivityPeriod::findOrFail($a['start_period_id']), 8), 'configuration' => ['program' => 'B', 'pv' => '250', 'activity_periods' => 8, 'name' => 'Start', 'variant' => 'Classic']];
    }
}
