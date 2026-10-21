<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Http\Request;
use stdClass;

/**
 * An administrator signs in as a partner with a dedicated token family that
 * records the administrator; leaving it issues the administrator a new pair.
 */
final class ImpersonationService
{
    public function __construct(private readonly MobileTokenService $tokens) {}

    public function isActive(Request $request): bool
    {
        return $this->actor($request) !== null;
    }

    /** The administrator behind the current request, while impersonation is active. */
    public function actor(Request $request): ?User
    {
        $token = $this->token($request);

        return $token === null ? null : $this->tokens->impersonator($token);
    }

    /** @return array<string, mixed> The token pair of the impersonated account. */
    public function begin(Request $request, User $admin, User $user): array
    {
        abort_unless($admin->role === UserRole::Admin && $admin->banned_at === null, 403);
        abort_if($this->token($request)?->impersonator_id !== null, 422, 'Impersonation уже активна.');
        abort_if($admin->is($user), 422, 'Нельзя войти в собственный аккаунт.');

        $this->revokeCurrent($request);

        return $this->tokens->issue($user, impersonatorId: $admin->id);
    }

    /** @return array{0: User, 1: array<string, mixed>} The administrator and a fresh token pair for them. */
    public function end(Request $request): array
    {
        $admin = $this->actor($request);
        abort_unless($admin instanceof User, 422, 'Impersonation не активна.');

        $this->revokeCurrent($request);

        return [$admin, $this->tokens->issue($admin)];
    }

    private function revokeCurrent(Request $request): void
    {
        $token = $this->token($request);
        if ($token !== null) {
            $this->tokens->revoke($token->family_id);
        }
    }

    private function token(Request $request): ?stdClass
    {
        $token = $request->attributes->get('access_token');

        return $token instanceof stdClass ? $token : null;
    }
}
