<?php

declare(strict_types=1);

namespace App\Http\Responses;

use App\Http\Resources\AccountResource;
use App\Models\User;
use App\Services\Auth\MobileTokenService;
use App\Services\ShoppingIntentService;
use App\Services\ShoppingRegion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The response of every operation that signs an account in: a new token
 * pair, the public account, its shopping region and, when a guest started a
 * purchase before signing in, the result of replaying it.
 */
final class AuthenticatedResponse
{
    public function __construct(
        private readonly MobileTokenService $tokens,
        private readonly ShoppingIntentService $intents,
        private readonly ShoppingRegion $regions,
    ) {}

    /** @param array<string, mixed> $extra */
    public function make(Request $request, User $user, bool $remember = false, int $status = 200, array $extra = []): JsonResponse
    {
        $request->setUserResolver(fn (): User => $user);
        $intent = $this->intents->complete($request, $user);

        return response()->json([
            'status' => 'authenticated',
            ...$extra,
            ...$this->tokens->issue($user),
            'remember' => $remember,
            'user' => AccountResource::make($user)->resolve($request),
            'region' => $this->regions->present($request),
            'intent' => $intent,
        ], $status);
    }
}
