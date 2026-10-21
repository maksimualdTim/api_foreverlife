<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Models\Notification;
use Illuminate\Database\Eloquent\ModelNotFoundException;

final class NotificationService
{
    public function getPage(
        int $userId,
        ?int $cursor,
        int $limit,
    ): array {
        $query = Notification::query()
            ->where(
                'user_id',
                $userId,
            );

        if ($cursor !== null) {
            $query->where(
                'id',
                '<',
                $cursor,
            );
        }

        $rows = $query
            ->orderByDesc('id')
            ->limit(
                $limit + 1,
            )
            ->get();

        $hasMore =
            $rows->count() > $limit;

        if ($hasMore) {
            $rows = $rows->take(
                $limit,
            );
        }

        $nextCursor =
            $hasMore
                ? $rows->last()?->id
                : null;

        return [
            'data' => $rows
                ->map(
                    static fn (
                        Notification $notification,
                    ): array => [
                        'id' => (string)
                            $notification->id,

                        'type' => $notification->type,

                        'title' => $notification->title,

                        'message' => $notification->message,

                        'data' => $notification->data,

                        'isRead' => $notification->read_at
                            !== null,

                        'readAt' => $notification
                            ->read_at
                            ?->toISOString(),

                        'createdAt' => $notification
                            ->created_at
                            ->toISOString(),
                    ],
                )
                ->values(),

            'meta' => [
                'nextCursor' => $nextCursor,

                'hasMore' => $hasMore,
            ],
        ];
    }

    public function getUnreadCount(
        int $userId,
    ): int {
        return Notification::query()
            ->where(
                'user_id',
                $userId,
            )
            ->whereNull(
                'read_at',
            )
            ->count();
    }

    public function markAsRead(
        int $userId,
        string $notificationId,
    ): void {
        $notification =
            Notification::query()
                ->where(
                    'user_id',
                    $userId,
                )
                ->where(
                    'id',
                    (int)
                    $notificationId,
                )
                ->first();

        if ($notification === null) {
            throw new ModelNotFoundException;
        }

        if (
            $notification->read_at
            === null
        ) {
            $notification->forceFill([
                'read_at' => now(),
            ])->save();
        }
    }

    public function markAllAsRead(
        int $userId,
    ): void {
        Notification::query()
            ->where(
                'user_id',
                $userId,
            )
            ->whereNull(
                'read_at',
            )
            ->update([
                'read_at' => now(),
            ]);
    }
}
