<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ActivityPeriod;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;

final class ActivityPeriodService
{
    public const TIMEZONE = 'Asia/Tashkent';

    public function at(?DateTimeInterface $timestamp = null): ActivityPeriod
    {
        $time = $timestamp === null ? CarbonImmutable::now(self::TIMEZONE) : CarbonImmutable::instance($timestamp)->setTimezone(self::TIMEZONE);
        $start = $time->startOfMonth()->addDays(7);
        if ($time->lessThan($start)) {
            $start = $start->subMonthNoOverflow();
        }
        $tiers = DB::table('bonus_settings')->orderByDesc('id')->value('cashback_tiers');

        return ActivityPeriod::firstOrCreate(['starts_at' => $start->utc()], ['ends_at' => $start->addMonthNoOverflow()->utc(), 'status' => 'open',
            'cashback_tiers' => is_string($tiers) ? json_decode($tiers, true, flags: JSON_THROW_ON_ERROR) : $tiers]);
    }

    public function previous(): ActivityPeriod
    {
        return $this->at($this->at()->starts_at->subSecond());
    }

    /** A program runs for the given number of months from its own activation date. */
    public function programExpiration(DateTimeInterface $activatedAt, int $months): CarbonImmutable
    {
        return CarbonImmutable::instance($activatedAt)->setTimezone(self::TIMEZONE)->addMonthsNoOverflow($months)->utc();
    }
}
