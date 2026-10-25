<?php

declare(strict_types=1);

namespace App\Services\Telegram;

use RuntimeException;

/** A Bot API error with what is needed to decide between retrying and giving up. */
final class TelegramApiException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly ?int $errorCode = null,
        public readonly ?string $description = null,
        public readonly ?int $retryAfter = null,
    ) {
        parent::__construct($message);
    }

    /** The person blocked the bot, deleted the account or never started the bot. */
    public function recipientUnreachable(): bool
    {
        return $this->errorCode === 403
            || ($this->errorCode === 400 && str_contains(strtolower((string) $this->description), 'chat not found'));
    }

    public function isRateLimited(): bool
    {
        return $this->errorCode === 429;
    }

    public function isTransient(): bool
    {
        return $this->errorCode === null || $this->errorCode === 429 || $this->errorCode >= 500;
    }
}
