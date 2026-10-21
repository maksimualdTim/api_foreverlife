<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\AccountResource;
use App\Http\Resources\DashboardResource;
use App\Http\Resources\OrderResource;
use App\Models\Order;
use App\Services\ActivityPeriodService;
use App\Services\DashboardService;
use App\Services\OutboxService;
use App\Services\ShoppingRegion;
use App\Services\Tree\StatusService;
use App\Services\Tree\TreeService;
use App\Services\WalletService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

final class CabinetController extends Controller
{
    public function dashboard(Request $request, DashboardService $dashboard, ActivityPeriodService $periods, OutboxService $outbox, ShoppingRegion $regions): array
    {
        return [
            'payouts' => DashboardResource::make($dashboard->overview($request, $periods, $outbox))->resolve($request),
            'user' => AccountResource::make($request->user())->resolve($request),
            'region' => $regions->present($request),
        ];
    }

    public function balance(Request $request, WalletService $wallet): array
    {
        return [
            'wallet' => [
                'balance' => (string) $request->user()->balance,
                'gift_balance' => (string) $request->user()->gift_balance,
                'asset' => 'BALANCE',
            ],
            'summary' => $wallet->monthlySummary($request->user()),
        ];
    }

    /** Ledger history of both wallets, newest first, by opaque cursor. */
    public function transactions(Request $request, WalletService $wallet): array
    {
        $validated = $request->validate([
            'cursor' => ['nullable', 'string'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return $wallet->transactionPage(
            request: $request,
            user: $request->user(),
            perPage: (int) ($validated['limit'] ?? 30),
        );
    }

    public function status(Request $request, StatusService $statuses): array
    {
        return ['status' => $statuses->getOverview($request->user()->id)];
    }

    public function tree(Request $request, TreeService $trees): array
    {
        return ['placed' => $trees->isPlaced($request->user()->id)];
    }

    public function orders(Request $request): AnonymousResourceCollection
    {
        $data = $request->validate(['per_page' => ['sometimes', 'integer', 'min:1', 'max:100'], 'page' => ['sometimes', 'integer', 'min:1']]);

        return OrderResource::collection(Order::where('user_id', $request->user()->id)->orderByDesc('id')->paginate($data['per_page'] ?? 20));
    }

    public function order(Request $request, Order $order): OrderResource
    {
        abort_unless($order->user_id === $request->user()->id, 404);

        return OrderResource::make($order->load('items'));
    }
}
