<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Enums\UserStatus;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use stdClass;

/**
 * Opaque access/refresh token pairs for every API client: the Flutter app
 * stores them itself, the Next.js frontend keeps them in HttpOnly cookies.
 * Only hashes are stored; refresh rotation detects reuse.
 */
final class MobileTokenService
{
    /** @return array{token_type: string, access_token: string, refresh_token: string, expires_in: int, refresh_expires_in: int} */
    public function issue(User $user, ?string $family = null, ?string $refreshDeadline = null, ?int $impersonatorId = null): array
    {
        $access = bin2hex(random_bytes(48));
        $refresh = bin2hex(random_bytes(64));
        $seconds = (int) config('mobile.access_token_seconds');
        $deadline = $refreshDeadline === null ? now()->addSeconds((int) config('mobile.refresh_token_seconds')) : Carbon::parse($refreshDeadline);
        DB::table('mobile_tokens')->insert([
            'user_id' => $user->id, 'family_id' => $family ?? (string) Str::uuid(),
            'impersonator_id' => $impersonatorId,
            'access_hash' => hash('sha256', $access), 'refresh_hash' => hash('sha256', $refresh),
            'password_fingerprint' => hash('sha256', $user->getAuthPassword()),
            'access_expires_at' => now()->addSeconds($seconds), 'refresh_expires_at' => $deadline,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return ['token_type' => 'Bearer', 'access_token' => $access, 'refresh_token' => $refresh,
            'expires_in' => $seconds, 'refresh_expires_in' => max(0, (int) now()->diffInSeconds($deadline, false))];
    }

    public function access(?string $token): ?stdClass
    {
        if ($token === null || strlen($token) !== 96) {
            return null;
        }

        return DB::table('mobile_tokens')->where('access_hash', hash('sha256', $token))->whereNull('revoked_at')
            ->whereNull('used_at')->where('access_expires_at', '>', now())->first();
    }

    /**
     * The account a token authenticates. A changed password invalidates every token;
     * blocked or inactive accounts are rejected unless a staff member impersonates them.
     * An impersonation token works only while that staff member may still use it.
     */
    public function user(stdClass $token): ?User
    {
        $user = User::find($token->user_id);
        if ($user === null || ! hash_equals($token->password_fingerprint, hash('sha256', $user->getAuthPassword()))) {
            return null;
        }
        if ($token->impersonator_id !== null) {
            return $this->impersonator($token, $user) === null ? null : $user;
        }
        if ($user->banned_at !== null || $user->status !== UserStatus::Active) {
            return null;
        }

        return $user;
    }

    /** The staff member acting through an impersonation token, while they may still manage the account. */
    public function impersonator(stdClass $token, ?User $target = null): ?User
    {
        if (! isset($token->impersonator_id) || $token->impersonator_id === null) {
            return null;
        }
        $actor = User::find((int) $token->impersonator_id);
        $target ??= User::find((int) $token->user_id);
        if ($actor === null || $target === null || $actor->is($target) || Gate::forUser($actor)->denies('manage-user', $target)) {
            return null;
        }

        return $actor;
    }

    /** @return array<string, mixed> */
    public function refresh(string $refresh, string $requestId): array
    {
        $pair = DB::transaction(function () use ($refresh, $requestId): ?array {
            $token = DB::table('mobile_tokens')->where('refresh_hash', hash('sha256', $refresh))->lockForUpdate()->first();
            if ($token === null || $token->revoked_at !== null || now()->gte($token->refresh_expires_at) || $this->user($token) === null) {
                return null;
            }
            if ($token->used_at !== null) {
                // Only an identical in-flight request may retry for ten seconds.
                if ($requestId !== '' && hash_equals((string) $token->rotation_key, hash('sha256', $requestId))
                    && now()->lt(Carbon::parse($token->used_at)->addSeconds(10)) && $token->replacement !== null) {
                    return json_decode(Crypt::decryptString($token->replacement), true, flags: JSON_THROW_ON_ERROR);
                }
                $this->revoke($token->family_id);

                return null;
            }
            $pair = $this->issue($this->user($token), $token->family_id, $token->refresh_expires_at, $token->impersonator_id === null ? null : (int) $token->impersonator_id);
            DB::table('mobile_tokens')->where('id', $token->id)->update([
                'used_at' => now(), 'rotation_key' => hash('sha256', $requestId),
                'replacement' => Crypt::encryptString(json_encode($pair, JSON_THROW_ON_ERROR)), 'updated_at' => now(),
            ]);

            return $pair;
        }, 3);
        if ($pair === null) {
            throw new AuthenticationException('Invalid or expired refresh token.');
        }

        return $pair;
    }

    public function revoke(string $family): void
    {
        DB::table('mobile_tokens')->where('family_id', $family)->update(['revoked_at' => now(), 'replacement' => null]);
    }

    public function logout(?string $access, ?string $refresh): void
    {
        $token = DB::table('mobile_tokens')->where(function (Builder $query) use ($access, $refresh): void {
            $query->where('access_hash', hash('sha256', $access ?? ''))->orWhere('refresh_hash', hash('sha256', $refresh ?? ''));
        })->first();
        if ($token !== null) {
            $this->revoke($token->family_id);
        }
    }
}
