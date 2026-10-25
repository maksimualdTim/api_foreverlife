<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\MitiMaterialFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A downloadable file; it is only ever streamed through the API after the access check. */
final class MitiMaterial extends Model
{
    /** @use HasFactory<MitiMaterialFactory> */
    use HasFactory;

    protected $fillable = [
        'category_id', 'title', 'description', 'original_filename', 'disk', 'storage_path', 'file_extension',
        'mime_type', 'file_size', 'sort_order', 'is_published', 'created_by', 'updated_by', 'legacy_id',
    ];

    protected function casts(): array
    {
        return ['file_size' => 'integer', 'sort_order' => 'integer', 'is_published' => 'boolean', 'legacy_id' => 'integer'];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(MitiMaterialCategory::class, 'category_id');
    }
}
