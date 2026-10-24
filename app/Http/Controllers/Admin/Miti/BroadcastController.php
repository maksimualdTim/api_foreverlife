<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Miti;

use App\Http\Controllers\Controller;
use App\Models\MitiBroadcast;
use App\Models\MitiBroadcastDelivery;
use App\Models\TelegramSubscriber;
use App\Services\Miti\BroadcastService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class BroadcastController extends Controller
{
    public function index(): JsonResponse
    {
        $broadcasts = MitiBroadcast::query()->with('author')->latest()->latest('id')
            ->paginate(20)->withPath('/office/admin/miti/broadcasts')->withQueryString();

        return response()->json([
            'active_subscribers' => TelegramSubscriber::query()->where('is_active', true)->count(),
            'broadcasts' => $broadcasts->through(fn (MitiBroadcast $broadcast): array => $this->present($broadcast)),
        ]);
    }

    public function show(MitiBroadcast $broadcast): JsonResponse
    {
        return response()->json(['broadcast' => [
            ...$this->present($broadcast->load('author')),
            'recent_errors' => MitiBroadcastDelivery::query()->where('broadcast_id', $broadcast->id)->whereNotNull('last_error')
                ->latest('updated_at')->limit(20)->pluck('last_error')->unique()->values(),
        ]]);
    }

    public function store(Request $request, BroadcastService $broadcasts): JsonResponse
    {
        $data = $request->validate([
            'text' => ['nullable', 'string', 'max:4096'],
            'file' => ['sometimes', 'nullable', 'file', 'max:51200'],
        ]);
        $broadcast = $broadcasts->create($data['text'] ?? null, $request->file('file'), $request->user());

        return response()->json(['broadcast' => $this->present($broadcast->refresh()->load('author'))], 201);
    }

    /** @return array<string, mixed> */
    private function present(MitiBroadcast $broadcast): array
    {
        return [
            'id' => $broadcast->id,
            'text' => $broadcast->text,
            'file_name' => $broadcast->file_name,
            'file_kind' => $broadcast->file_kind,
            'file_size' => $broadcast->file_size,
            'status' => $broadcast->status->value,
            'total_recipients' => $broadcast->total_recipients,
            'sent_count' => $broadcast->sent_count,
            'failed_count' => $broadcast->failed_count,
            'blocked_count' => $broadcast->blocked_count,
            'last_error' => $broadcast->last_error,
            'author' => $broadcast->author === null ? null : trim($broadcast->author->first_name.' '.$broadcast->author->last_name),
            'created_at' => $broadcast->created_at?->toISOString(),
            'started_at' => $broadcast->started_at?->toISOString(),
            'completed_at' => $broadcast->completed_at?->toISOString(),
        ];
    }
}
