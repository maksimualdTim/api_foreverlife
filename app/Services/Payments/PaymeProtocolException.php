<?php

declare(strict_types=1);

namespace App\Services\Payments;

use RuntimeException;

final class PaymeProtocolException extends RuntimeException
{
    /**
     * @param  array{ru: string, uz: string, en: string}|string  $message
     */
    public function __construct(
        public readonly int $protocolCode,
        string|array $message,
        public readonly ?string $data = null,
    ) {
        parent::__construct(is_string($message) ? $message : $message['en']);

        $this->localizedMessage = $message;
    }

    /** @var array{ru: string, uz: string, en: string}|string */
    public readonly string|array $localizedMessage;

    /** @return array{code: int, message: string|array, data?: string} */
    public function toArray(): array
    {
        $error = [
            'code' => $this->protocolCode,
            'message' => $this->localizedMessage,
        ];

        if ($this->data !== null) {
            $error['data'] = $this->data;
        }

        return $error;
    }
}
