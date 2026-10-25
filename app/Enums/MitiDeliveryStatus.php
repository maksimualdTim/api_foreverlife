<?php

declare(strict_types=1);

namespace App\Enums;

enum MitiDeliveryStatus: string
{
    case Pending = 'pending';
    case Sent = 'sent';
    case Failed = 'failed';
    /** The person blocked the bot or never started it. */
    case Blocked = 'blocked';
}
