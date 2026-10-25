<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserRankHistory;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

final class GiftAdminTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_only_administrators_and_managers_manage_gifts(): void
    {
        $this->getJson('/api/v1/admin/gift/users')->assertUnauthorized();
        $this->actingAs(User::factory()->create())->getJson('/api/v1/admin/gift/users')->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'accountant']))->getJson('/api/v1/admin/gift/users')->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'manager']))->getJson('/api/v1/admin/gift/users')->assertOk();
        $this->actingAs(User::factory()->create(['role' => 'admin']))->getJson('/api/v1/admin/gift/users')->assertOk();
    }

    public function test_marking_and_unmarking_a_gift(): void
    {
        $manager = User::factory()->create(['role' => 'manager']);
        $partner = User::factory()->create(['first_name' => 'Иван', 'last_name' => 'Петров']);

        $this->actingAs($manager)->postJson('/api/v1/admin/gift/users', [
            'user_id' => $partner->public_id,
            'checked' => true,
        ])->assertOk()->assertJsonPath('success', true);

        $partner->refresh();
        $this->assertTrue($partner->gift_received);
        $this->assertNotNull($partner->gifted_at);

        $this->getJson('/api/v1/admin/gift/users?is_gift=yes')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('items.0.id', $partner->public_id)
            ->assertJsonPath('items.0.fio', 'Иван Петров')
            ->assertJsonPath('items.0.is_gift', true);

        $this->postJson('/api/v1/admin/gift/users', [
            'user_id' => $partner->public_id,
            'checked' => false,
        ])->assertOk();

        $partner->refresh();
        $this->assertFalse($partner->gift_received);
        $this->assertNull($partner->gifted_at);
        $this->getJson('/api/v1/admin/gift/users?is_gift=yes')->assertJsonPath('total', 0);
    }

    public function test_unknown_user_is_rejected(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->postJson('/api/v1/admin/gift/users', ['user_id' => 'missing', 'checked' => true])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('user_id');
    }

    public function test_filters_by_status_award_date_and_search(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $leader = User::factory()->create(['current_rank' => 1, 'first_name' => 'Лидия']);
        $bronze = User::factory()->create(['current_rank' => 2]);

        UserRankHistory::create(['user_id' => $leader->id, 'rank' => 1, 'awarded_at' => '2026-10-10 10:00:00+00']);
        UserRankHistory::create(['user_id' => $bronze->id, 'rank' => 2, 'awarded_at' => '2026-09-01 10:00:00+00']);

        $this->actingAs($admin)->getJson('/api/v1/admin/gift/users?status=1')
            ->assertJsonPath('total', 1)
            ->assertJsonPath('items.0.id', $leader->public_id)
            ->assertJsonPath('items.0.status', 1);

        $this->getJson('/api/v1/admin/gift/users?status_date_from=2026-10-01&status_date_to=2026-10-31')
            ->assertJsonPath('total', 1)
            ->assertJsonPath('items.0.id', $leader->public_id);

        $this->getJson('/api/v1/admin/gift/users?status=-1')
            ->assertJsonPath('total', 1)
            ->assertJsonPath('items.0.id', $admin->public_id);

        $this->getJson('/api/v1/admin/gift/users?'.http_build_query(['q' => 'Лидия']))
            ->assertJsonPath('total', 1)
            ->assertJsonPath('items.0.id', $leader->public_id);

        $this->getJson('/api/v1/admin/gift/users?limit=2&page=2')
            ->assertJsonPath('total', 3)
            ->assertJsonCount(1, 'items');
    }
}
