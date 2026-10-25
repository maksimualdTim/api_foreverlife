<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\HasTranslationGroup;
use Database\Factories\MitiMaterialCategoryFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A folder of downloadable files in one language. */
final class MitiMaterialCategory extends Model
{
    /** @use HasFactory<MitiMaterialCategoryFactory> */
    use HasFactory;

    use HasTranslationGroup;

    protected $fillable = [
        'language', 'translation_group', 'title', 'description', 'required_rank', 'sort_order', 'is_published',
        'created_by', 'updated_by', 'legacy_id',
    ];

    protected function casts(): array
    {
        return ['required_rank' => 'integer', 'sort_order' => 'integer', 'is_published' => 'boolean', 'legacy_id' => 'integer'];
    }

    public function materials(): HasMany
    {
        return $this->hasMany(MitiMaterial::class, 'category_id');
    }
}
