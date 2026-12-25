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

    /*
     * Packages are stored as letters:
     *   A — Start
     *   B — Pro
     *   C — Elite
     */

    /** @var array<string, string> Step (binary) bonus rate (%) by the recipient's package. */
    private const STEP_RATES = ['A' => '8', 'B' => '12', 'C' => '12'];

    /** @var array<string, string> Hamkor bonus rate (%) by the sponsor's package. */
    private const HAMKOR_RATES = ['A' => '8', 'B' => '10', 'C' => '10'];

    /** @var array<string, string> The most one accrual pays as the step and Hamkor bonuses together, by the recipient's package. */
    private const PAYOUT_LIMITS = ['A' => '600', 'B' => '4000', 'C' => '4000'];

    public function __construct(private readonly ActivityPeriodService $periods) {}

    /** Query bindings carry no offset, so moments are always compared in UTC. */
    public static function utc(DateTimeInterface $at): CarbonImmutable
    {
        return CarbonImmutable::instance($at)->utc();
    }

    /** @param 'A'|'B'|'C' $program */
    public static function stepRate(string $program): string
    {
        return self::STEP_RATES[$program];
    }

    /** @param 'A'|'B'|'C' $program */
    public static function hamkorRate(string $program): string
    {
        return self::HAMKOR_RATES[$program];
    }

    /** @param 'A'|'B'|'C' $program */
    public static function payoutLimit(string $program): string
    {
        return self::PAYOUT_LIMITS[$program];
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
     * What a package bought at the given moment does to the user's running Pro or Elite: the same or a higher package runs
     * until the later of the two dates, Pro bought on Elite replaces it. An upgrade from Pro to Elite is not such a purchase.
     *
     * @param  'B'|'C'  $program
     * @return array{type: 'extension'|'downgrade', current: UserProgram, expires_at: CarbonImmutable}|null
     */
    public function packageChange(int $userId, string $program, CarbonImmutable $expiresAt, DateTimeInterface $at): ?array
    {
        $current = $this->activeProgram($userId, $at);
        if ($current === null || $current->program === 'A' || $current->program < $program) {
            return null;
        }
        $running = UserProgram::where('user_id', $userId)->where('program', $program)->where('activated_at', '<=', self::utc($at))->where('expires_at', '>', self::utc($at))->orderByDesc('expires_at')->first();

        return ['type' => $current->program === $program ? 'extension' : 'downgrade', 'current' => $current,
            'expires_at' => $running === null ? $expiresAt : $expiresAt->max($running->expires_at)];
    }

    /**
     * Records the programs a regular-balance order activates. Pro bought on a running Elite replaces it. Must run inside
     * the checkout transaction, after the order's items and PV events were written.
     */
    public function activateForOrder(User $user, Order $order): void
    {
        $at = self::utc($order->created_at);
        $activated = [];
        foreach ($order->items as $item) {
            $snapshot = $item->snapshot ?? [];
            if (($snapshot['bonus_eligible'] ?? false) !== true || ! in_array($item->type, ['package_purchase', 'package_upgrade'], true)
                || ! in_array($snapshot['program'] ?? null, ['B', 'C'], true)) {
                continue;
            }
            UserProgram::create(['user_id' => $user->id, 'program' => $snapshot['program'], 'activated_at' => $at, 'expires_at' => $snapshot['expires_at'], 'order_item_id' => $item->id]);
            $activated[] = $snapshot['program'];
        }
        if ($activated !== [] && ! in_array('C', $activated, true)) {
            UserProgram::where('user_id', $user->id)->where('program', 'C')->where('expires_at', '>', $at)->update(['expires_at' => $at]);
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
