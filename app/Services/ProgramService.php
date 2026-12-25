<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use App\Models\UserProgram;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * Programs run from their own activation date: the Start program (stored as A) for one month from a single order with enough products,
 * Pro (B) and Elite (C) for the package's number of months from the package purchase.
 */
final class ProgramService
{
    /** The least PV of separate products in one order that activates the Start program. */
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
     * Whether a regular-balance order gives its PV: the partner is active or the order itself activates a program. Smaller
     * orders of an inactive partner count for nothing, not even after the partner becomes active.
     *
     * @param  list<array{type: string, line_pv: string}>  $lines  the lines of the cart quote
     */
    public function earnsPv(int $userId, array $lines, DateTimeInterface $at): bool
    {
        $products = array_filter($lines, fn (array $line): bool => $line['type'] === 'product_purchase');
        $productPv = array_reduce($products, fn (BigDecimal $sum, array $line): BigDecimal => $sum->plus($line['line_pv']), BigDecimal::zero());

        return count($products) < count($lines) || $productPv->isGreaterThanOrEqualTo(self::START_PROGRAM_PV) || $this->activeProgram($userId, $at) !== null;
    }

    /**
     * Records the programs a regular-balance order activates. Pro bought on a running Elite replaces it. Must run inside
     * the checkout transaction, after the order's items were written.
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
        $productPv = $order->items->where('type', 'product_purchase')
            ->reduce(fn (BigDecimal $sum, OrderItem $item): BigDecimal => $sum->plus(BigDecimal::of($item->pv)->multipliedBy($item->quantity)), BigDecimal::zero());
        $this->activateStartProgram($user, $at, (string) $productPv);
    }

    /**
     * Activates the Start program of an inactive user when the separate products of one order reach the threshold. Orders are never added up.
     */
    public function activateStartProgram(User $user, DateTimeInterface $at, string $orderPv): ?UserProgram
    {
        $at = self::utc($at);
        if (BigDecimal::of($orderPv)->isLessThan(self::START_PROGRAM_PV) || $this->activeProgram($user->id, $at) !== null) {
            return null;
        }

        return UserProgram::create(['user_id' => $user->id, 'program' => 'A', 'activated_at' => $at, 'expires_at' => $this->periods->programExpiration($at, 1)]);
    }
}
