<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\User;
use RuntimeException;

final class PublicIdGenerator
{
    public function generate(
        string $market,
    ): string {
        for (
            $attempt = 0;
            $attempt < 50;
            $attempt++
        ) {
            $publicId =
                (string)
                random_int(
                    1_000_000,
                    99_999_999,
                );

            $exists =
                User::query()
                    ->where(
                        'market',
                        $market,
                    )
                    ->where(
                        'public_id',
                        $publicId,
                    )
                    ->exists();

            if (! $exists) {
                return $publicId;
            }
        }

        throw new RuntimeException(
            'Unable to generate public ID.',
        );
    }
}
