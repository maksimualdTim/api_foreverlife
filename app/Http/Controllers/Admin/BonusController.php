<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ActivityPeriod;
use App\Models\BonusPayout;
use App\Models\BonusSettlement;
use App\Models\OutboxEvent;
use App\Models\UserPeriodActivity;
use Brick\Math\BigDecimal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class BonusController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['period_id' => ['nullable', 'integer', 'exists:activity_periods,id']]);
        $periodId = $data['period_id'] ?? ActivityPeriod::orderByDesc('starts_at')->value('id');

        return response()->json(['periods' => ActivityPeriod::orderByDesc('starts_at')->paginate(24)->withPath('/office/admin/bonuses')->withQueryString(), 'periodId' => $periodId,
            'totals' => BonusPayout::where('activity_period_id', $periodId)->selectRaw('type, SUM(amount) AS amount, COUNT(DISTINCT user_id) AS recipients')->groupBy('type')->get(),
            'activityCounts' => UserPeriodActivity::where('activity_period_id', $periodId)->selectRaw('is_active, COUNT(*) AS count')->groupBy('is_active')->get(),
            'settlement' => BonusSettlement::where('activity_period_id', $periodId)->orderByDesc('run_at')->first(),
            'pendingEvents' => OutboxEvent::whereNull('processed_at')->orderBy('id')->paginate(20, pageName: 'events_page')->withPath('/office/admin/bonuses')->withQueryString(),
            'settings' => DB::table('bonus_settings')->orderByDesc('id')->first()]);
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate(['tiers' => ['required', 'array', 'min:1', 'max:10'], 'tiers.*.minimum' => ['required', 'decimal:0,2', 'min:0', 'max:999999999999'], 'tiers.*.rate' => ['required', 'decimal:0,4', 'min:0', 'max:100']]);
        $previous = null;
        foreach ($data['tiers'] as $index => $tier) {
            $minimum = BigDecimal::of((string) $tier['minimum']);
            if (($index === 0 && ! $minimum->isZero()) || ($previous !== null && $minimum->isLessThanOrEqualTo($previous))) {
                throw ValidationException::withMessages(['tiers' => __('commerce.tiersInvalid')]);
            }
            $previous = $minimum;
        }
        DB::table('bonus_settings')->insert(['cashback_tiers' => json_encode($data['tiers'], JSON_THROW_ON_ERROR), 'updated_by_user_id' => $request->user()->id, 'created_at' => now(), 'updated_at' => now()]);

        return response()->json(['settings' => DB::table('bonus_settings')->orderByDesc('id')->first()]);
    }
}
