<?php

declare(strict_types=1);

namespace App\Http\Controllers\Office;

use App\Http\Controllers\Controller;
use App\Services\Notifications\NotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    public function __construct(
        private readonly NotificationService $notifications,
    ) {}

    public function index(
        Request $request,
    ): JsonResponse {
        $validated = $request->validate([
            'cursor' => [
                'nullable',
                'integer',
                'min:0',
            ],

            'limit' => [
                'nullable',
                'integer',
                'min:1',
                'max:50',
            ],
        ]);

        $page = $this->notifications->getPage(
            userId: $request->user()->id,
            cursor: isset($validated['cursor'])
                ? (int) $validated['cursor']
                : null,
            limit: isset($validated['limit'])
                ? (int) $validated['limit']
                : 10,
        );

        return response()->json(
            $page,
        );
    }

    public function unreadCount(
        Request $request,
    ): JsonResponse {
        return response()->json([
            'count' => $this->notifications
                ->getUnreadCount(
                    $request->user()->id,
                ),
        ]);
    }

    public function markAsRead(
        Request $request,
        string $notification,
    ): JsonResponse {
        $this->notifications->markAsRead(
            userId: $request->user()->id,
            notificationId: $notification,
        );

        return response()->json([
            'ok' => true,
        ]);
    }

    public function markAllAsRead(
        Request $request,
    ): JsonResponse {
        $this->notifications->markAllAsRead(
            $request->user()->id,
        );

        return response()->json([
            'ok' => true,
        ]);
    }
}
