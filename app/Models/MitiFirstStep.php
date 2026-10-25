<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/** One step of the onboarding playlist: a video every partner may watch. */
final class MitiFirstStep extends Model
{
    use SoftDeletes;

    protected $fillable = ['language', 'video_id', 'title', 'description', 'sort_order', 'is_active', 'legacy_id'];

    protected function casts(): array
    {
        return ['sort_order' => 'integer', 'is_active' => 'boolean', 'legacy_id' => 'integer'];
    }

    public function video(): BelongsTo
    {
        return $this->belongsTo(MitiVideo::class, 'video_id');
    }
}
