<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Resources\AccountResource;
use App\Models\CartItem;
use App\Services\Auth\ImpersonationService;
use App\Services\Auth\MobileTokenService;
use App\Services\ShoppingRegion;
use Illuminate\Http\Request;

/** The signed-in account, token rotation, sign-out and the language preference. */
final class AuthController extends Controller
{
    /** @return array<string, mixed> */
    public function me(Request $request, ShoppingRegion $regions): array
    {
        return ['user' => AccountResource::make($request->user())->resolve($request), 'region' => $regions->present($request)];
    }

    /**
     * Who is visiting (guests included): account, shopping region, cart size and
     * impersonation, for the website chrome.
     *
     * @return array<string, mixed>
     */
    public function session(Request $request, ShoppingRegion $regions, ImpersonationService $impersonation): array
    {
        $user = $request->user();
        $impersonating = $user !== null && $impersonation->isActive($request);

        return [
            'user' => $user === null ? null : AccountResource::make($user)->resolve($request),
            'region' => $regions->present($request),
            'cartCount' => $user === null ? 0 : (int) CartItem::query()->where('user_id', $user->id)->sum('quantity'),
            'impersonation' => [
                'active' => $impersonating,
                'fundsLocked' => $impersonating && $impersonation->locksFunds($request),
                'user' => $impersonating ? ['publicId' => $user->public_id, 'firstName' => $user->first_name, 'lastName' => $user->last_name] : null,
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function refresh(Request $request, MobileTokenService $tokens): array
    {
        $data = $request->validate(['refresh_token' => ['required', 'string', 'size:128']]);
        $requestId = $request->header('X-Refresh-Request', '');
        abort_if(strlen($requestId) > 128, 422);

        return $tokens->refresh($data['refresh_token'], $requestId);
    }

    /** @return array{message: string} */
    public function logout(Request $request, MobileTokenService $tokens): array
    {
        $data = $request->validate(['refresh_token' => ['nullable', 'string', 'size:128']]);
        $tokens->logout($request->bearerToken(), $data['refresh_token'] ?? null);
        $request->session()->invalidate();

        return ['message' => __('Logged out.')];
    }

    /** @return array{locale: string} */
    public function locale(Request $request): array
    {
        $data = $request->validate(['locale' => ['required', 'string', 'in:ru,uz,kk']]);
        $request->session()->put('locale', $data['locale']);
        $request->user()?->forceFill(['locale' => $data['locale']])->save();
        app()->setLocale($data['locale']);

        return $data;
    }
}
