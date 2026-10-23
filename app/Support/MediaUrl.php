<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Media files (public/website/media, the public disk under /storage) are
 * served by the API. Stored paths stay relative; responses carry absolute
 * URLs so the website and the mobile app load them from the API origin.
 */
final class MediaUrl
{
    public static function absolute(?string $url): ?string
    {
        if ($url === null || ! str_starts_with($url, '/') || str_starts_with($url, '//')) {
            return $url;
        }

        return rtrim((string) config('app.url'), '/').$url;
    }

    /** Resolves every candidate of a srcset attribute ("/a.webp 400w, /b.webp 800w"). */
    public static function srcset(?string $srcset): ?string
    {
        if ($srcset === null || trim($srcset) === '') {
            return $srcset;
        }

        return implode(', ', array_map(function (string $candidate): string {
            $parts = preg_split('/\s+/', trim($candidate), 2);

            return trim(self::absolute($parts[0]).' '.($parts[1] ?? ''));
        }, explode(',', $srcset)));
    }
}
