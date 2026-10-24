<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\MitiVideoStatus;
use App\Models\Concerns\HasTranslationGroup;
use App\Support\MitiAsset;
use Database\Factories\MitiVideoFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/** A Bunny Stream video; its language and section are those of its category. */
final class MitiVideo extends Model
{
    /** @use HasFactory<MitiVideoFactory> */
    use HasFactory;

    use HasTranslationGroup;
    use SoftDeletes;

    protected $fillable = [
        'category_id', 'translation_group', 'bunny_video_id', 'title', 'description', 'duration_seconds', 'sort_order',
        'status', 'is_published', 'thumbnail_url', 'preview_path', 'created_by', 'updated_by', 'legacy_id',
    ];

    protected function casts(): array
    {
        return [
            'status' => MitiVideoStatus::class,
            'duration_seconds' => 'integer',
            'sort_order' => 'integer',
            'is_published' => 'boolean',
            'legacy_id' => 'integer',
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(MitiVideoCategory::class, 'category_id');
    }

    public function progress(): HasMany
    {
        return $this->hasMany(MitiVideoProgress::class, 'video_id');
    }

    /** The image partners see: an uploaded preview, else Bunny's thumbnail. */
    public function coverUrl(): ?string
    {
        return MitiAsset::url($this->preview_path) ?? $this->thumbnail_url;
    }

    /** @param Builder<MitiVideo> $query */
    #[Scope]
    protected function watchable(Builder $query): void
    {
        $query->where('is_published', true)->where('status', MitiVideoStatus::Ready);
    }

    /** @param Builder<MitiVideo> $query */
    #[Scope]
    protected function ordered(Builder $query): void
    {
        $query->orderBy('sort_order')->orderBy('id');
    }
}
