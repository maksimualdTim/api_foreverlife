<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\Storage;

/**
 * Preview images are stored on the public disk (miti/...); imported rows may
 * keep an absolute URL when the legacy file could not be copied.
 */
final class MitiAsset
{
    public static function url(?string $path): ?string
    {
        if ($path === null || $path === '') {
            return null;
        }

        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            return $path;
        }

        return MediaUrl::absolute(Storage::disk('public')->url($path));
    }
}
