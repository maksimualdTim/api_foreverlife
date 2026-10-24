<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\MitiAsset;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

final class MitiNews extends Model
{
    use SoftDeletes;

    protected $table = 'miti_news';

    protected $fillable = ['language', 'author_id', 'title', 'content', 'preview_path', 'is_active', 'legacy_id'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'legacy_id' => 'integer'];
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    public function previewUrl(): ?string
    {
        return MitiAsset::url($this->preview_path);
    }
}
