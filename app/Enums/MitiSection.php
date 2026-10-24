<?php

declare(strict_types=1);

namespace App\Enums;

/** The two video libraries of MITI: lessons and the media gallery. */
enum MitiSection: string
{
    case Learning = 'learning';
    case Media = 'media';
}
