<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\OrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class OrderController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate(['q' => ['nullable', 'string', 'max:100'], 'status' => ['nullable', 'in:processing,delivered'], 'type' => ['nullable', 'in:product_purchase,package_purchase,package_upgrade,mixed_purchase'], 'wallet' => ['nullable', 'in:regular_balance,gift_balance']]);
        $orders = Order::when($filters['q'] ?? '', fn ($query, $term) => $query->where(function ($query) use ($term): void {
            $query->where('public_id', 'ilike', '%'.$term.'%')->orWhereRaw("user_snapshot->>'phone' ILIKE ?", ['%'.$term.'%'])->orWhereRaw("concat(user_snapshot->>'first_name',' ',user_snapshot->>'last_name') ILIKE ?", ['%'.$term.'%']);
        }));
        foreach (['status', 'type', 'wallet'] as $field) {
            if (! empty($filters[$field])) {
                $orders->where($field, $filters[$field]);
            }
        }

        return response()->json(['orders' => $orders->orderByDesc('id')->paginate(30)->withPath('/office/admin/orders')->withQueryString(), 'filters' => $filters]);
    }

    public function show(Order $order): JsonResponse
    {
        return response()->json(['order' => $order->load('items')]);
    }

    public function update(Request $request, Order $order, OrderService $orders): JsonResponse
    {
        $request->validate(['status' => ['required', 'in:delivered']]);
        $orders->deliver($order);

        return response()->json(['order' => $order->refresh()->load('items')]);
    }
}
