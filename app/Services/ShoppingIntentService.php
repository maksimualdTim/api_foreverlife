<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Favorite;
use App\Models\Package;
use App\Models\Product;
use App\Models\User;
use App\Support\FrontendPaths;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ShoppingIntentService
{
    public function __construct(private readonly CartService $cart) {}

    /** @param array<string, mixed> $data */
    public function favorite(Request $request, array $data): bool
    {
        $user = $request->user();
        $this->cart->authorize($user);
        $key = $data['type'] === 'package_purchase' ? 'package_id' : 'product_id';
        if ($key === 'package_id') {
            Package::where('is_active', true)->findOrFail($data[$key]);
        } else {
            Product::findOrFail($data[$key]);
        }
        $attributes = ['user_id' => $user->id, $key => $data[$key]];

        return DB::transaction(function () use ($user, $attributes, $data): bool {
            User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $favorite = array_key_exists('favorite', $data) ? (bool) $data['favorite'] : ! Favorite::where($attributes)->exists();
            if ($favorite) {
                Favorite::firstOrCreate($attributes);
            } else {
                Favorite::where($attributes)->delete();
            }

            return $favorite;
        });
    }

    /**
     * Keeps a guest's add-to-cart or favorite in the workflow session until
     * the guest signs in or registers.
     *
     * @param  array<string, mixed>  $intent
     */
    public function remember(Request $request, array $intent, string $locale): void
    {
        $request->session()->put('shopping.intent', [...$intent, 'locale' => $locale]);
    }

    /**
     * Replays the remembered intent for the account that just signed in.
     *
     * @return array{action: string, status: 'completed'|'failed', url: string, error?: string}|null
     */
    public function complete(Request $request, User $user): ?array
    {
        $intent = $request->session()->pull('shopping.intent');
        if (! is_array($intent)) {
            return null;
        }
        $locale = $intent['locale'];
        $favorites = $intent['action'] === 'favorites';
        $request->setUserResolver(fn (): User => $user);
        try {
            if ($favorites) {
                $this->favorite($request, [...$intent, 'favorite' => $intent['favorite'] ?? true]);
            } else {
                $this->cart->add($user, $intent);
            }
        } catch (ValidationException|ModelNotFoundException|AuthorizationException) {
            return ['action' => $intent['action'], 'status' => 'failed', 'url' => FrontendPaths::cart($locale), 'error' => __('commerce.actionUnavailable')];
        }

        return ['action' => $intent['action'], 'status' => 'completed', 'url' => $favorites ? FrontendPaths::favorites($locale) : FrontendPaths::cart($locale)];
    }
}
