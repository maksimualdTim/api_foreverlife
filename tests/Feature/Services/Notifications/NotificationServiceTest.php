<?php

declare(strict_types=1);

namespace Tests\Feature\Services\Notifications;

use App\Models\Notification;
use App\Models\User;
use App\Services\Notifications\NotificationService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class NotificationServiceTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_cursor_pagination_and_unread_counts_are_scoped_to_current_user(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $old = $this->notification($user);
        $new = $this->notification($user);
        $this->notification($other);
        $service = app(NotificationService::class);
        $page = $service->getPage($user->id, null, 1);
        $this->assertSame((string) $new->id, $page['data'][0]['id']);
        $this->assertTrue($page['meta']['hasMore']);
        $next = $service->getPage($user->id, $page['meta']['nextCursor'], 1);
        $this->assertSame((string) $old->id, $next['data'][0]['id']);
        $this->assertFalse($next['meta']['hasMore']);
        $this->assertSame(2, $service->getUnreadCount($user->id));
        $service->markAllAsRead($user->id);
        $this->assertSame(0, $service->getUnreadCount($user->id));
        $this->assertSame(1, $service->getUnreadCount($other->id));
    }

    public function test_read_is_idempotent_and_another_users_notification_is_not_found(): void
    {
        $this->freezeTime();
        $user = User::factory()->create();
        $notification = $this->notification($user);
        $service = app(NotificationService::class);
        $service->markAsRead($user->id, (string) $notification->id);
        $readAt = $notification->fresh()->read_at->toISOString();
        $this->travel(1)->minutes();
        $service->markAsRead($user->id, (string) $notification->id);
        $this->assertSame($readAt, $notification->fresh()->read_at->toISOString());
        $this->expectException(ModelNotFoundException::class);
        $service->markAsRead(User::factory()->create()->id, (string) $notification->id);
    }

    private function notification(User $user): Notification
    {
        return Notification::create(['user_id' => $user->id, 'type' => 'test', 'title' => 'Title', 'message' => 'Message']);
    }
}
