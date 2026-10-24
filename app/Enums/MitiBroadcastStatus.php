<?php

declare(strict_types=1);

namespace App\Enums;

enum MitiBroadcastStatus: string
{
    case Queued = 'queued';
    case Sending = 'sending';
    case Completed = 'completed';
    case Failed = 'failed';
}
