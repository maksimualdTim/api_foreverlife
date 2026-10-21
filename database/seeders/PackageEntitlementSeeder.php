<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\PackageEntitlement;
use Illuminate\Database\Seeder;

class PackageEntitlementSeeder extends Seeder
{
    public function run(): void
    {
        PackageEntitlement::factory()->create();
    }
}
