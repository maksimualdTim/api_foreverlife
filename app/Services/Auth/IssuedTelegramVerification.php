<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\TelegramVerification;

final readonly class IssuedTelegramVerification
{
    public function __construct(public TelegramVerification $verification, public string $token) {}

    /** @return array{id: int, token: string} */
    public function sessionState(): array
    {
        return ['id' => $this->verification->id, 'token' => $this->token];
    }
}
