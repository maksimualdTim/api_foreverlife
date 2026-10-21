<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\PackageVariant;
use Illuminate\Database\Seeder;

class PackageVariantSeeder extends Seeder
{
    public function run(): void
    {
        PackageVariant::factory()->create();
    }
}
