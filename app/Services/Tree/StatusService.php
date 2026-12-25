<?php

declare(strict_types=1);

namespace App\Services\Tree;

use App\Enums\PartnerRank;
use App\Models\User;
use App\Models\UserRankHistory;
use App\Repositories\TreeRepository;
use App\Services\OutboxService;
use App\Services\ProgramService;
use Brick\Math\BigDecimal;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;

class StatusService
{
    /**
     * Условия статусов «Life Bonus»: объём в меньшей ветке (левая + правая)
     * и число лично приглашённых партнёров со статусом не ниже partner_rank.
     * Пересчёт только повышает статус: полученный ранее статус сохраняется,
     * даже если пользователь не проходит по текущим условиям.
     */
    private const RULES = [
        [
            'rank' => 0,
            'volume' => '0',
            'partners' => 0,
            'partner_rank' => 0,
        ],
        [
            'rank' => 1,
            'volume' => 2000,
            'partners' => 2,
            'partner_rank' => 0,
        ],
        [
            'rank' => 2,
            'volume' => 10000,
            'partners' => 2,
            'partner_rank' => 0,
        ],
        [
            'rank' => 3,
            'volume' => 25000,
            'partners' => 2,
            'partner_rank' => 1,
        ],
        [
            'rank' => 4,
            'volume' => 50000,
            'partners' => 2,
            'partner_rank' => 2,
        ],
        [
            'rank' => 5,
            'volume' => 95000,
            'partners' => 2,
            'partner_rank' => 3,
        ],
        [
            'rank' => 6,
            'volume' => 190000,
            'partners' => 2,
            'partner_rank' => 4,
        ],
        [
            'rank' => 7,
            'volume' => 380000,
            'partners' => 2,
            'partner_rank' => 5,
        ],
        [
            'rank' => 8,
            'volume' => 720000,
            'partners' => 4,
            'partner_rank' => 6,
        ],
        [
            'rank' => 9,
            'volume' => 1500000,
            'partners' => 4,
            'partner_rank' => 7,
        ],
    ];

    public function __construct(
        private readonly TreeRepository $repository,
    ) {}

    public function getOverview(
        int $userId,
    ): array {
        $user = User::query()->findOrFail($userId);
        $currentRank = PartnerRank::tryFrom($user->current_rank ?? PartnerRank::None->value) ?? PartnerRank::None;

        $volumes =
            $this->repository
                ->getUpgradeVolumes(
                    $userId,
                );

        $left =
            BigDecimal::of(
                $volumes['left'],
            );

        $right =
            BigDecimal::of(
                $volumes['right'],
            );

        $matched =
            $left->isLessThan(
                $right,
            )
                ? $left
                : $right;

        $partners =
            $this->repository
                ->getDirectPartners(
                    $userId,
                );

        $statuses = [];

        foreach (
            self::RULES as $rule
        ) {
            $rank =
                PartnerRank::from(
                    $rule['rank'],
                );

            $items = [];

            if (
                $rule['partners']
                > 0
            ) {
                foreach (
                    $partners as $partner
                ) {
                    $partnerRank =
                        PartnerRank::from(
                            (int) $partner->rank,
                        );

                    if (
                        $partnerRank->value
                        < $rule[
                            'partner_rank'
                        ]
                    ) {
                        continue;
                    }

                    $items[] = [
                        'publicId' => $partner->public_id,

                        'firstName' => $partner->first_name,

                        'lastName' => $partner->last_name,

                        'statusCode' => $partnerRank->code(),
                    ];
                }
            }

            $statuses[] = [
                'code' => $rank->code(),

                'name' => $rank->name(),

                'achieved' => $currentRank->value >= $rank->value,

                'purchase' => $rank === PartnerRank::Partner ? [
                    'current' => $currentRank === PartnerRank::None ? 0 : 1,
                    'required' => 1,
                ] : null,

                'volume' => [
                    'current' => (string) $matched,

                    'required' => $rule['volume'],
                ],

                'partners' => [
                    'current' => count($items),

                    'required' => $rule['partners'],

                    'items' => $items,
                ],
            ];
        }

        return [
            'currentStatus' => $currentRank->status(),

            'leftVolume' => (string) $volumes['left'],
            'rightVolume' => (string) $volumes['right'],

            'statuses' => $statuses,
        ];
    }

    /** @param array<int> $affectedIds
     * @param  array<int>  $qualifiedPurchasers
     * @param  ?DateTimeInterface  $awardedAt  when the new ranks were reached, now by default
     */
    public function recalculate(array $affectedIds, array $qualifiedPurchasers = [], ?DateTimeInterface $awardedAt = null): void
    {
        DB::select("SELECT pg_advisory_xact_lock(hashtextextended('mlm:ranks', 0))");
        $queue = array_values(array_unique($affectedIds));
        while ($queue !== []) {
            $id = array_shift($queue);
            $user = User::whereKey($id)->lockForUpdate()->first();
            if ($user === null) {
                continue;
            }
            $rank = (int) ($user->current_rank ?? -1);
            if (in_array($id, $qualifiedPurchasers, true)) {
                $rank = max(0, $rank);
            }
            $volumes = $this->repository->getUpgradeVolumes($id);
            $matched = BigDecimal::of($volumes['left'])->isLessThan($volumes['right']) ? $volumes['left'] : $volumes['right'];
            $partners = $this->repository->getDirectPartners($id);
            foreach (self::RULES as $rule) {
                if ($rule['rank'] === 0 || BigDecimal::of($matched)->isLessThan($rule['volume'])) {
                    continue;
                }
                $qualified = count(array_filter($partners, fn (object $partner): bool => (int) $partner->rank >= $rule['partner_rank']));
                if ($qualified >= $rule['partners']) {
                    $rank = max($rank, $rule['rank']);
                }
            }
            $previousRank = (int) ($user->current_rank ?? -1);
            if ($rank > $previousRank) {
                $user->forceFill(['current_rank' => $rank])->save();
                UserRankHistory::create(['user_id' => $id, 'rank' => $rank, 'awarded_at' => ProgramService::utc($awardedAt ?? now())]);
                if ($rank >= 2) {
                    // Travel and car bonuses are granted in the background, in this transaction's outbox.
                    app(OutboxService::class)->record('rank-rewards:'.$id.':'.$rank, 'rank_rewards', ['user_id' => $id, 'from' => $previousRank, 'to' => $rank]);
                }
                if ($user->sponsor_id !== null) {
                    $queue[] = $user->sponsor_id;
                }
            }
        }
    }
}
