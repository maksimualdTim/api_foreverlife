<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Package;
use App\Models\RankReward;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Travel and car (auto) bonuses earned by rank, as in the legacy backoffice
 * (`GrantTripsForNewRanks`, `GrantMissingCarBonusesUpToRank`).
 *
 * Travel: one trip for each rank from Bronze to Emerald; Bronze and Silver
 * give a second trip when a Pro package was bought within 30 days of the
 * partner's first package purchase. Auto: one car bonus for each rank from
 * Platinum to Prime. Slots are unique, so granting is idempotent.
 */
final class RankRewardService
{
    /** @var array<int, string> rank => travel amount (у.е.) */
    public const TRAVEL_AMOUNTS = [2 => '500', 3 => '700', 4 => '1000', 5 => '500', 6 => '500', 7 => '500'];

    /** @var array<int, string> rank => car bonus amount (у.е.) */
    public const AUTO_AMOUNTS = [5 => '12000', 6 => '17000', 7 => '22000', 8 => '60000', 9 => '100000'];

    /** Legacy `bolimlarga` id of the Pro package. */
    private const LEGACY_PRO_PACKAGE_ID = 3;

    private const PRO_WINDOW_DAYS = 30;

    /**
     * Grants the rewards of every rank above $fromRank up to $toRank that the
     * partner does not have yet.
     *
     * @return array<int, array{type: string, rank: int, slot: int, amount: string, awarded_at: CarbonImmutable}> the rewards that are (or, in a dry run, would be) created
     */
    public function grant(User $user, int $fromRank, int $toRank, bool $dryRun = false): array
    {
        $planned = [];
        $proQualified = null;
        for ($rank = max($fromRank + 1, 2); $rank <= min($toRank, 9); $rank++) {
            $awardedAt = $this->awardedAt($user, $rank);
            if ($awardedAt === null) {
                continue;
            }
            if (isset(self::TRAVEL_AMOUNTS[$rank])) {
                $slots = 1;
                if ($rank <= 3) {
                    $proQualified ??= $this->boughtProWithinWindow($user);
                    $slots = $proQualified ? 2 : 1;
                }
                for ($slot = 1; $slot <= $slots; $slot++) {
                    $planned[] = ['type' => RankReward::TYPE_TRAVEL, 'rank' => $rank, 'slot' => $slot, 'amount' => self::TRAVEL_AMOUNTS[$rank], 'awarded_at' => $awardedAt];
                }
            }
            if (isset(self::AUTO_AMOUNTS[$rank])) {
                $planned[] = ['type' => RankReward::TYPE_AUTO, 'rank' => $rank, 'slot' => 1, 'amount' => self::AUTO_AMOUNTS[$rank], 'awarded_at' => $awardedAt];
            }
        }
        $existing = RankReward::where('user_id', $user->id)->get(['type', 'rank', 'slot'])
            ->map(fn (RankReward $reward): string => $reward->type.':'.$reward->rank.':'.$reward->slot)->flip();
        $missing = array_values(array_filter($planned, fn (array $reward): bool => ! $existing->has($reward['type'].':'.$reward['rank'].':'.$reward['slot'])));
        if ($dryRun || $missing === []) {
            return $missing;
        }
        $now = now();
        $created = [];
        foreach ($missing as $reward) {
            $inserted = DB::table('rank_rewards')->insertOrIgnore([...$reward, 'user_id' => $user->id, 'awarded_at' => $reward['awarded_at'], 'created_at' => $now, 'updated_at' => $now]);
            if ($inserted === 1) {
                $created[] = $reward;
            }
        }

        return $created;
    }

    /** First time the partner held this rank or a higher one (a jump records only the final rank). */
    private function awardedAt(User $user, int $rank): ?CarbonImmutable
    {
        $value = DB::table('user_rank_history')->where('user_id', $user->id)->where('rank', '>=', $rank)->min('awarded_at');

        return $value === null ? null : CarbonImmutable::parse($value);
    }

    private function boughtProWithinWindow(User $user): bool
    {
        $packages = DB::table('order_items')->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.user_id', $user->id)->whereIn('order_items.type', ['package_purchase', 'package_upgrade']);
        $first = (clone $packages)->min('orders.created_at');
        if ($first === null) {
            return false;
        }
        $start = CarbonImmutable::parse($first);
        $proIds = Package::where('code', 'pro')->pluck('id')->map(fn (int $id): string => (string) $id)->all();

        return (clone $packages)->where('orders.created_at', '>=', $start)->where('orders.created_at', '<', $start->addDays(self::PRO_WINDOW_DAYS))
            ->where(function ($query) use ($proIds): void {
                $query->whereRaw("order_items.snapshot->>'legacy_package_id' = ?", [(string) self::LEGACY_PRO_PACKAGE_ID]);
                if ($proIds !== []) {
                    $query->orWhereIn(DB::raw("order_items.snapshot->>'package_id'"), $proIds);
                }
            })->exists();
    }
}
