<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\ActivityPeriodService;
use App\Services\Reports\SalesSummary;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Admin start page (legacy /admin/dashboard): sales for a range of office days, the whole history by default. */
final class DashboardController extends Controller
{
    public function __invoke(Request $request, SalesSummary $summary): JsonResponse
    {
        $filters = $request->validate(['from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'], 'market' => ['nullable', 'in:UZ,KZ']]);
        $day = fn (string $date): CarbonImmutable => CarbonImmutable::parse($date, ActivityPeriodService::TIMEZONE)->startOfDay();

        return response()->json([
            'balance' => $request->user()->balance,
            'filters' => array_filter($filters),
            ...$summary->build(
                isset($filters['from']) ? $day($filters['from'])->utc() : null,
                isset($filters['to']) ? $day($filters['to'])->addDay()->utc() : null,
                $filters['market'] ?? null,
            ),
        ]);
    }
}
