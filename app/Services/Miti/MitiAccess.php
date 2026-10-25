<?php

declare(strict_types=1);

namespace App\Services\Miti;

use App\Enums\PartnerRank;
use App\Models\User;

/**
 * The single MITI access rule, kept from the legacy API: content opens when
 * the partner's effective rank reaches the category's required rank. An
 * administrator's override replaces the partner rank in both directions.
 * Ranks are read on every request, so a rank change applies immediately.
 */
final class MitiAccess
{
    public function effectiveRank(User $user): int
    {
        return $user->miti_rank_override ?? $user->current_rank ?? PartnerRank::None->value;
    }

    public function allows(User $user, int $requiredRank): bool
    {
        return $this->effectiveRank($user) >= $requiredRank;
    }

    public static function rankCode(int $rank): string
    {
        return (PartnerRank::tryFrom($rank) ?? PartnerRank::None)->code();
    }

    /** @return list<string> */
    public static function languages(): array
    {
        return config('miti.languages');
    }

    /** The requested content language, else the request language, else the first one. */
    public static function language(?string $requested): string
    {
        $languages = self::languages();
        foreach ([$requested, app()->getLocale()] as $candidate) {
            if (is_string($candidate) && in_array($candidate, $languages, true)) {
                return $candidate;
            }
        }

        return $languages[0];
    }
}
