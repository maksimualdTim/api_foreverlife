<?php

declare(strict_types=1);

namespace App\Http\Controllers\Office;

use App\Enums\ChangePasswordResult;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\ChangePasswordRequest;
use App\Http\Resources\AccountResource;
use App\Services\Auth\ChangePasswordService;
use App\Services\Auth\ImpersonationService;
use App\Services\Auth\MobileTokenService;
use Illuminate\Http\JsonResponse;

class SettingsController extends Controller
{
    public function __construct(
        private readonly ChangePasswordService $changePasswordService,
    ) {}

    /**
     * A new password signs out every other client (their token fingerprints no
     * longer match); the client that changed it receives a fresh token pair.
     */
    public function updatePassword(
        ChangePasswordRequest $request,
        MobileTokenService $tokens,
        ImpersonationService $impersonation,
    ): JsonResponse {
        $validated = $request->validated();
        $user = $request->user();
        $current = $request->attributes->get('access_token');
        $actor = $impersonation->actor($request);

        $result = $this->changePasswordService->change(
            user: $user,
            currentPassword: $validated['current_password'],
            newPassword: $validated['new_password'],
        );

        if ($result === ChangePasswordResult::InvalidCurrentPassword) {
            return response()->json([
                'code' => $result->value,
                'message' => 'Current password is invalid.',
            ], 422);
        }

        if ($result === ChangePasswordResult::PasswordSameAsCurrent) {
            return response()->json([
                'code' => $result->value,
                'message' => 'New password must differ from current password.',
            ], 422);
        }

        if ($current !== null) {
            $tokens->revoke($current->family_id);
        }

        return response()->json([
            'ok' => true,
            ...$tokens->issue($user->refresh(), impersonatorId: $actor?->id),
            'user' => AccountResource::make($user)->resolve($request),
        ]);
    }
}
