<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use Illuminate\Support\Str;

/**
 * Language versions of one piece of content share a translation_group uuid.
 * A new row starts in a group of its own until an admin links it.
 */
trait HasTranslationGroup
{
    protected static function bootHasTranslationGroup(): void
    {
        static::creating(function (self $model): void {
            $model->translation_group ??= (string) Str::uuid();
        });
    }
}
