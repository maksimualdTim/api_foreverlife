<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;

final class Package extends Model
{
    use HasFactory;

    /** Shop programs: code => program letter (A — Start, B — Pro, C — Elite; Start is not sold as a package). */
    public const PROGRAMS = ['pro' => 'B', 'elite' => 'C'];

    protected $guarded = [];

    protected $appends = ['image_url'];

    public function getImageUrlAttribute(): ?string
    {
        return $this->image_path === null ? null : Storage::disk('public')->url($this->image_path);
    }

    protected function casts(): array
    {
        return ['prices' => 'array', 'pv' => 'decimal:2', 'activity_periods' => 'integer', 'is_active' => 'boolean'];
    }

    public function variants(): HasMany
    {
        return $this->hasMany(PackageVariant::class);
    }

    /** @param Builder<Package> $query */
    #[Scope]
    protected function programs(Builder $query): void
    {
        $query->whereIn('code', array_keys(self::PROGRAMS))->orderByRaw("CASE code WHEN 'pro' THEN 0 ELSE 1 END");
    }
}
