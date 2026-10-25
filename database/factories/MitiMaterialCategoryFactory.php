<?php

namespace Database\Factories;

use App\Models\MitiMaterialCategory;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MitiMaterialCategory>
 */
class MitiMaterialCategoryFactory extends Factory
{
    public function definition(): array
    {
        return [
            'language' => 'ru',
            'title' => fake()->sentence(2),
            'required_rank' => -1,
            'sort_order' => 0,
            'is_published' => true,
        ];
    }
}
