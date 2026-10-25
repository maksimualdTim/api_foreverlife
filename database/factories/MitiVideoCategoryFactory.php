<?php

namespace Database\Factories;

use App\Enums\MitiSection;
use App\Models\MitiVideoCategory;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MitiVideoCategory>
 */
class MitiVideoCategoryFactory extends Factory
{
    public function definition(): array
    {
        return [
            'section' => MitiSection::Learning,
            'language' => 'ru',
            'title' => fake()->sentence(3),
            'description' => fake()->sentence(),
            'required_rank' => -1,
            'sort_order' => fake()->numberBetween(0, 100),
            'is_published' => true,
            'bunny_collection_id' => fake()->uuid(),
        ];
    }

    public function media(): static
    {
        return $this->state(['section' => MitiSection::Media]);
    }

    public function requiresRank(int $rank): static
    {
        return $this->state(['required_rank' => $rank]);
    }
}
