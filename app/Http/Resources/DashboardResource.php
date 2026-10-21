<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Enums\PartnerRank;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Arr;

final class DashboardResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $data = $this->resource;
        $activity = $data['activity'];

        return [
            'period' => $data['period'],
            'periods' => $data['periods'],
            'isCurrent' => $data['isCurrent'],
            'bonuses' => $data['bonuses'],
            'total' => $data['total'],
            'localTotal' => $data['localTotal'],
            'remainingPv' => $data['remainingPv'],
            'matchedPv' => $data['matchedPv'],
            'wallets' => $data['wallets'],
            'rank' => $data['rank'],
            'rankCode' => (PartnerRank::tryFrom($data['rank']) ?? PartnerRank::None)->code(),
            'activity' => $activity === null ? null : Arr::only($activity->toArray(), [
                'is_active', 'program', 'personal_pv', 'personal_pv_without_upgrade',
                'left_pv', 'right_pv', 'left_pv_without_upgrade', 'right_pv_without_upgrade',
                'expires_at', 'recalculated_at',
            ]),
            'rankVolumes' => $data['rankVolumes'] === null ? null : Arr::only((array) $data['rankVolumes'], [
                'left_volume_with_upgrade', 'right_volume_with_upgrade',
                'left_volume_without_upgrade', 'right_volume_without_upgrade',
            ]),
        ];
    }
}
