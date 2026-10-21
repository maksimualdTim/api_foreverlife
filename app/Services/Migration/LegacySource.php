<?php

declare(strict_types=1);

namespace App\Services\Migration;

final class LegacySource
{
    public function __construct(
        public readonly string $market,
        public readonly string $connection,
    ) {}
}
