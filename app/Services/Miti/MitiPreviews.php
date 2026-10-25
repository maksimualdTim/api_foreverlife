<?php

declare(strict_types=1);

namespace App\Services\Miti;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/** Preview images of categories, videos and news on the public disk. */
final class MitiPreviews
{
    /**
     * Applies an upload or a removal and returns the new path, deleting the
     * replaced file when it was ours (imported absolute URLs are left alone).
     */
    public function replace(?string $current, ?UploadedFile $file, bool $remove, string $folder): ?string
    {
        if ($file === null && ! $remove) {
            return $current;
        }
        $this->delete($current);

        return $file === null ? null : $file->store('miti/'.$folder, 'public');
    }

    public function delete(?string $path): void
    {
        if ($path !== null && str_starts_with($path, 'miti/')) {
            Storage::disk('public')->delete($path);
        }
    }
}
