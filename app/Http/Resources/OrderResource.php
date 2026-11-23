<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Order;
use App\Support\MediaUrl;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Arr;

/** @mixin Order */
final class OrderResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            ...Arr::only($this->resource->toArray(), [
                'public_id', 'type', 'wallet', 'status', 'total', 'original_total',
                'exchange_rate', 'currency', 'pv', 'product_count', 'created_at',
                'converted_at', 'delivered_at', 'delivery_method', 'delivery_snapshot',
            ]),
            'is_legacy' => $this->resource->legacy_id !== null,
            'items' => $this->whenLoaded('items', fn () => $this->items->map(fn ($item): array => [
                ...Arr::only($item->toArray(), ['id', 'type', 'name', 'sku', 'quantity', 'original_price', 'converted_price', 'line_total', 'pv']),
                'image' => MediaUrl::absolute($item->image),
                'contents' => array_map(fn (array $content): array => [...Arr::only($content, ['name', 'quantity']), 'image' => MediaUrl::absolute($content['image'] ?? null)], $item->contents ?? []),
                'program' => $item->snapshot['program'] ?? null,
                'activity_periods' => $item->snapshot['activity_periods'] ?? null,
                'activation' => Arr::only($item->snapshot ?? [], ['program', 'granted_pv', 'bonus_eligible', 'activity_periods', 'expires_at', 'source', 'original_start']),
            ])),
        ];
    }
}
