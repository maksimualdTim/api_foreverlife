<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin User */
final class AccountResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'publicId' => $this->public_id,
            'firstName' => $this->first_name,
            'lastName' => $this->last_name,
            'phone' => $this->phone,
            'role' => $this->role->value,
            'market' => $this->market,
            'locale' => $this->locale ?? 'ru',
            'telegramLinked' => $this->telegram_user_id !== null,
        ];
    }
}
