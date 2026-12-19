<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Order;
use App\Models\PvEvent;
use App\Models\User;
use App\Models\UserProgram;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * Programs run from their own activation date: the Start program (stored as A) for one month once the user has bought enough products,
 * Pro (B) and Elite (C) for the package's number of months from the package purchase.
 */
final class ProgramService
{
    public const START_PROGRAM_PV = '25';

    public function __construct(private readonly ActivityPeriodService $periods) {}

    /** Query bindings carry no offset, so moments are always compared in UTC. */
    public static function utc(DateTimeInterface $at): CarbonImmutable
    {
        return CarbonImmutable::instance($at)->utc();
    }

    public static function rate(?string $program): string
    {
        return in_array($program, ['B', 'C'], true) ? '12' : '8';
    }

    /**
     * The highest program each user has active at the given moment; inactive users are absent.
     *
     * @param  array<int>  $userIds
     * @return array<int, UserProgram>
     */
    public function activeAt(array $userIds, DateTimeInterface $at): array
    {
        if ($userIds === []) {
            return [];
        }
        $at = self::utc($at);
        $active = [];
        foreach (UserProgram::whereIn('user_id', array_values(array_unique($userIds)))->where('activated_at', '<=', $at)->where('expires_at', '>', $at)
            ->orderBy('program')->orderBy('expires_at')->get() as $program) {
            $active[$program->user_id] = $program;
        }

        return $active;
    }

    public function activeProgram(int $userId, DateTimeInterface $at): ?UserProgram
    {
        return $this->activeAt([$userId], $at)[$userId] ?? null;
    }

    /**
     * The program whose rate applies to a payout at the given moment: the active one, otherwise the most recent one.
     *
     * @param  array<int>  $userIds
     * @return array<int, string>
     */
    public function rateProgramsAt(array $userIds, DateTimeInterface $at): array
    {
        if ($userIds === []) {
            return [];
        }
        $at = self::utc($at);
        $programs = UserProgram::whereIn('user_id', array_values(array_unique($userIds)))->where('activated_at', '<=', $at)
            ->selectRaw('DISTINCT ON (user_id) user_id, program')
            ->orderBy('user_id')->orderByRaw('(expires_at > ?) DESC', [$at])->orderByDesc('program')->orderByDesc('expires_at')
            ->get()->mapWithKeys(fn (UserProgram $program): array => [$program->user_id => $program->program])->all();

        return $programs;
    }

    /**
     * Records the programs a regular-balance order activates. Must run inside the checkout transaction, after the
     * order's items and PV events were written.
     */
    public function activateForOrder(User $user, Order $order): void
    {
        $at = self::utc($order->created_at);
        foreach ($order->items as $item) {
            $snapshot = $item->snapshot ?? [];
            if (($snapshot['bonus_eligible'] ?? false) !== true || ! in_array($item->type, ['package_purchase', 'package_upgrade'], true)
                || ! in_array($snapshot['program'] ?? null, ['B', 'C'], true)) {
                continue;
            }
            UserProgram::create(['user_id' => $user->id, 'program' => $snapshot['program'], 'activated_at' => $at, 'expires_at' => $snapshot['expires_at'], 'order_item_id' => $item->id]);
        }
        $this->activateStartProgram($user, $at);
    }

    /**
     * Activates the Start program once the PV bought since the user's last program ended reaches the threshold.
     */
    public function activateStartProgram(User $user, DateTimeInterface $at): ?UserProgram
    {
        $at = self::utc($at);
        if ($this->activeProgram($user->id, $at) !== null) {
            return null;
        }
        $since = UserProgram::where('user_id', $user->id)->where('expires_at', '<=', $at)->max('expires_at');
        $pv = (string) (PvEvent::where('user_id', $user->id)->where('occurred_at', '<=', $at)->when($since !== null, fn ($query) => $query->where('occurred_at', '>=', $since))->sum('amount') ?? '0');
        if (BigDecimal::of($pv)->isLessThan(self::START_PROGRAM_PV)) {
            return null;
        }

        return UserProgram::create(['user_id' => $user->id, 'program' => 'A', 'activated_at' => $at, 'expires_at' => $this->periods->programExpiration($at, 1)]);
    }
}
