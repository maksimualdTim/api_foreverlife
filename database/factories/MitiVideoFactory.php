<?php

namespace Database\Factories;

use App\Enums\MitiVideoStatus;
use App\Models\MitiVideo;
use App\Models\MitiVideoCategory;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MitiVideo>
 */
class MitiVideoFactory extends Factory
{
    public function definition(): array
    {
        return [
            'category_id' => MitiVideoCategory::factory(),
            'bunny_video_id' => fake()->uuid(),
            'title' => fake()->sentence(4),
            'description' => fake()->sentence(),
            'duration_seconds' => 600,
            'sort_order' => fake()->numberBetween(0, 100),
            'status' => MitiVideoStatus::Ready,
            'is_published' => true,
            'thumbnail_url' => 'https://vz-test.b-cdn.net/thumbnail.jpg',
        ];
    }
}
