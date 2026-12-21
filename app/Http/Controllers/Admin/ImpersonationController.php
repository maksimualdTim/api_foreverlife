<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\AccountResource;
use App\Models\User;
use App\Services\Auth\ImpersonationService;
use App\Services\ShoppingRegion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** An administrator or a manager signs in as a partner and back; both answer with the token pair to use next. */
final class ImpersonationController extends Controller
{
    public function store(Request $request, User $user, ImpersonationService $impersonation, ShoppingRegion $regions): JsonResponse
    {
        $admin = $request->user();
        abort_unless($admin instanceof User, 401);

        $tokens = $impersonation->begin($request, $admin, $user);
        $request->setUserResolver(fn (): User => $user);

        return response()->json([
            'status' => 'impersonating',
            ...$tokens,
            'user' => AccountResource::make($user)->resolve($request),
            'region' => $regions->present($request),
        ]);
    }

    public function destroy(Request $request, ImpersonationService $impersonation, ShoppingRegion $regions): JsonResponse
    {
        [$admin, $tokens] = $impersonation->end($request);
        $request->setUserResolver(fn (): User => $admin);

        return response()->json([
            'status' => 'authenticated',
            ...$tokens,
            'user' => AccountResource::make($admin)->resolve($request),
            'region' => $regions->present($request),
        ]);
    }
}
