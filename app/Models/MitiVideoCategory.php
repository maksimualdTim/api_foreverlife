<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\MitiSection;
use App\Models\Concerns\HasTranslationGroup;
use App\Support\MitiAsset;
use Database\Factories\MitiVideoCategoryFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A lesson section or media category in one language; it maps to one Bunny collection. */
final class MitiVideoCategory extends Model
{
    /** @use HasFactory<MitiVideoCategoryFactory> */
    use HasFactory;

    use HasTranslationGroup;

    protected $fillable = [
        'section', 'language', 'translation_group', 'title', 'description', 'preview_path', 'required_rank',
        'sort_order', 'is_published', 'bunny_collection_id', 'created_by', 'updated_by', 'legacy_id',
    ];

    protected function casts(): array
    {
        return [
            'section' => MitiSection::class,
            'required_rank' => 'integer',
            'sort_order' => 'integer',
            'is_published' => 'boolean',
            'legacy_id' => 'integer',
        ];
    }

    public function videos(): HasMany
    {
        return $this->hasMany(MitiVideo::class, 'category_id');
    }

    public function previewUrl(): ?string
    {
        return MitiAsset::url($this->preview_path);
    }
}
