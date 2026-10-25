<?php

declare(strict_types=1);

namespace App\Enums;

/** Encoding state of a Bunny Stream video; only Ready videos are shown to partners. */
enum MitiVideoStatus: string
{
    case Created = 'created';
    case Uploading = 'uploading';
    case Processing = 'processing';
    case Ready = 'ready';
    case Failed = 'failed';

    /** Bunny Stream status codes (0 created … 4 finished, 5/6 failed). */
    public static function fromBunny(int $status): self
    {
        return match ($status) {
            0 => self::Created,
            1 => self::Uploading,
            4 => self::Ready,
            5, 6 => self::Failed,
            default => self::Processing,
        };
    }
}
