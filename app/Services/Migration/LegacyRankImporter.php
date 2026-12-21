<?php

declare(strict_types=1);

namespace App\Services\Migration;

use App\Enums\PartnerRank;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use RuntimeException;

final class LegacyRankImporter
{
    public function __construct(
        private readonly Connection $target,
    ) {}

    /**
     * Загружает наивысший статус каждого legacy пользователя.
     *
     * Полученный статус не отнимается, поэтому берём максимум,
     * а не последнюю запись history, и не перепроверяем его
     * по текущим условиям StatusService.
     *
     * @return array<int, array{
     *     user_key: int,
     *     rank: int,
     *     awarded_at: int
     * }>
     */
    public function load(
        Connection $legacy,
        LegacySource $source,
    ): array {
        $rows = $legacy->select(
            <<<'SQL'
            SELECT
                ranked.user_key,
                ranked.rank,
                ranked.awarded_at

            FROM (
                SELECT
                    u.`key` AS user_key,

                    urh.rank,
                    urh.awarded_at,

                    ROW_NUMBER() OVER (
                        PARTITION BY urh.user_id

                        ORDER BY
                            urh.rank DESC,
                            urh.awarded_at DESC,
                            urh.id DESC
                    ) AS row_num

                FROM user_rank_history urh

                INNER JOIN users u
                    ON u.id = urh.user_id

                WHERE u.`key` > 0
            ) ranked

            WHERE ranked.row_num = 1
            SQL,
        );

        $ranks = [];

        foreach ($rows as $row) {
            $userKey = (int) $row->user_key;

            $rankValue = (int) $row->rank;

            $rank = PartnerRank::tryFrom(
                $rankValue,
            );

            if ($rank === null) {
                throw new RuntimeException(
                    sprintf(
                        '[%s] Invalid legacy rank: user_key=%d rank=%d',
                        $source->market,
                        $userKey,
                        $rankValue,
                    ),
                );
            }

            $ranks[] = [
                'user_key' => $userKey,

                'rank' => $rank->value,

                'awarded_at' => (int) $row->awarded_at,
            ];
        }

        return $ranks;
    }

    /**
     * @param array<int, array{
     *     user_key: int,
     *     rank: int,
     *     awarded_at: int
     * }> $ranks
     * @param  array<int, int>  $mapping
     *                                    legacy key => target users.id
     */
    public function import(
        LegacySource $source,
        array $ranks,
        array $mapping,
    ): void {
        $now = CarbonImmutable::now();

        foreach ($ranks as $rank) {
            $userKey =
                $rank['user_key'];

            $userId =
                $mapping[$userKey]
                ?? null;

            if ($userId === null) {
                throw new RuntimeException(
                    sprintf(
                        '[%s] User mapping not found for rank: legacy_key=%d',
                        $source->market,
                        $userKey,
                    ),
                );
            }

            $partnerRank =
                PartnerRank::tryFrom(
                    $rank['rank'],
                );

            if ($partnerRank === null) {
                throw new RuntimeException(
                    sprintf(
                        '[%s] Invalid rank during import: legacy_key=%d rank=%d',
                        $source->market,
                        $userKey,
                        $rank['rank'],
                    ),
                );
            }

            /*
             * users.current_rank — основной источник
             * текущего статуса в новой системе.
             */
            $affected = $this->target
                ->table('users')
                ->where(
                    'id',
                    $userId,
                )
                ->update([
                    'current_rank' => $partnerRank->value,

                    'updated_at' => $now,
                ]);

            if ($affected !== 1) {
                throw new RuntimeException(
                    sprintf(
                        '[%s] Unexpected current rank update count: legacy_key=%d user_id=%d rows=%d',
                        $source->market,
                        $userKey,
                        $userId,
                        $affected,
                    ),
                );
            }

            /*
             * Пока сохраняем также legacy запись
             * наивысшего статуса в history
             * (не всю историю).
             */
            $this->target
                ->table(
                    'user_rank_history',
                )
                ->insert([
                    'user_id' => $userId,

                    'rank' => $partnerRank->value,

                    'awarded_at' => CarbonImmutable::createFromTimestamp(
                        $rank[
                            'awarded_at'
                        ],
                    ),

                    'created_at' => $now,
                ]);
        }
    }
}
