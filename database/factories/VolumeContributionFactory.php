<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\User;
use App\Models\VolumeContribution;
use App\Services\ActivityPeriodService;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<VolumeContribution> */
class VolumeContributionFactory extends Factory
{
    public function definition(): array
    {
        return ['activity_period_id' => fn () => app(ActivityPeriodService::class)->at()->id, 'purchaser_id' => User::factory(), 'ancestor_id' => User::factory(), 'side' => 'left', 'with_upgrade' => '0', 'without_upgrade' => '0'];
    }
}
