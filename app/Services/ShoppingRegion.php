<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\PaymentSetting;
use Illuminate\Http\Request;

/**
 * Resolves the market whose prices a visitor sees: signed-in users are bound
 * to the country of their phone number, guests pick one (the clients send it
 * as the `X-Region` header; the frontend remembers it in its `region` cookie).
 */
final class ShoppingRegion
{
    public const HEADER = 'X-Region';

    public const DEFAULT = 'UZ';

    /** @var array<string, string> */
    public const CURRENCIES = [
        'UZ' => 'UZS',
        'KZ' => 'KZT',
    ];

    public function forRequest(Request $request): string
    {
        $user = $request->user();

        if ($user !== null) {
            return $user->shoppingMarket() === 'KZ' ? 'KZ' : 'UZ';
        }

        $chosen = $request->header(self::HEADER);

        return is_string($chosen) && array_key_exists($chosen, self::CURRENCIES) ? $chosen : self::DEFAULT;
    }

    /**
     * @return array{code: string, currency: string, rate: string, locked: bool}
     */
    public function present(Request $request): array
    {
        $code = $this->forRequest($request);
        $settings = PaymentSetting::query()->find(1);
        $rate = $settings === null ? '0' : (string) ($code === 'KZ' ? $settings->usd_kzt_rate : $settings->usd_uzs_rate);

        return [
            'code' => $code,
            'currency' => self::CURRENCIES[$code],
            'rate' => $rate,
            'locked' => $request->user() !== null,
        ];
    }
}
