<?php

namespace Database\Factories;

use App\Models\MitiMaterial;
use App\Models\MitiMaterialCategory;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MitiMaterial>
 */
class MitiMaterialFactory extends Factory
{
    public function definition(): array
    {
        $name = fake()->uuid();

        return [
            'category_id' => MitiMaterialCategory::factory(),
            'title' => fake()->sentence(2),
            'original_filename' => 'catalog.pdf',
            'disk' => 'local',
            'storage_path' => 'ru/materials/'.$name.'.pdf',
            'file_extension' => 'pdf',
            'mime_type' => 'application/pdf',
            'file_size' => 7,
            'sort_order' => 0,
            'is_published' => true,
        ];
    }
}
