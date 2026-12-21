<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class AdminRoleAccessTest extends TestCase
{
    use LazilyRefreshDatabase;

    /** @return array<string, array{string, list<string>}> Role and the admin route names it may open. */
    public static function staffSections(): array
    {
        return [
            'partner' => ['partner', []],
            'accountant' => ['accountant', []],
            'storekeeper' => ['storekeeper', ['admin.orders.']],
            'manager' => ['manager', ['admin.users.index', 'admin.users.update', 'admin.users.ban', 'admin.users.unban', 'admin.users.impersonate', 'admin.reports.ranks', 'admin.gift.', 'admin.miti.']],
        ];
    }

    /** @param  list<string>  $allowed */
    #[DataProvider('staffSections')]
    public function test_every_other_admin_route_is_closed_to_the_role(string $role, array $allowed): void
    {
        $this->actingAs(User::factory()->create(['role' => $role]));
        $target = User::factory()->create();
        $order = Order::factory()->create();
        $checked = 0;

        foreach (Route::getRoutes() as $route) {
            $name = (string) $route->getName();
            if (! str_starts_with($name, 'admin.') || array_filter($allowed, fn (string $prefix): bool => str_starts_with($name, $prefix)) !== []) {
                continue;
            }
            $uri = strtr($route->uri(), ['{user:public_id}' => $target->public_id, '{user}' => $target->public_id, '{order}' => $order->public_id, '{section}' => 'learning', '{type}' => 'invite']);
            $response = $this->json($route->methods()[0], '/'.preg_replace('/\{[^}]+\}/', '1', $uri));
            // A missing record answers 404 before authorization; nothing may get further than that.
            $this->assertContains($response->status(), [403, 404], $route->methods()[0].' '.$uri.' ('.$name.')');
            $checked++;
        }

        $this->assertGreaterThan(30, $checked);
    }

    public function test_storekeeper_opens_and_delivers_orders(): void
    {
        $order = Order::factory()->create(['status' => 'processing']);
        $this->actingAs(User::factory()->create(['role' => 'storekeeper']));

        $this->getJson('/api/v1/admin/orders')->assertOk()->assertJsonPath('orders.data.0.public_id', $order->public_id);
        $this->getJson('/api/v1/admin/orders/'.$order->public_id)->assertOk();
        $this->patchJson('/api/v1/admin/orders/'.$order->public_id, ['status' => 'delivered'])->assertOk()->assertJsonPath('order.status', 'delivered');
    }

    public function test_manager_opens_users_and_statuses(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'manager']));

        $this->getJson('/api/v1/admin/users')->assertOk();
        $this->getJson('/api/v1/admin/reports/ranks')->assertOk();
    }

    public function test_manager_edits_a_partner_but_never_the_role(): void
    {
        $partner = User::factory()->create();
        $data = ['first_name' => 'Новое', 'last_name' => 'Имя', 'phone' => '+998901110022'];
        $this->actingAs(User::factory()->create(['role' => 'manager']));

        $this->patchJson('/api/v1/admin/users/'.$partner->public_id, [...$data, 'role' => 'admin'])
            ->assertUnprocessable()->assertJsonValidationErrors('role');
        $this->assertDatabaseHas('users', ['id' => $partner->id, 'role' => 'partner', 'phone' => $partner->phone]);

        $this->patchJson('/api/v1/admin/users/'.$partner->public_id, $data)->assertOk();
        $this->assertDatabaseHas('users', ['id' => $partner->id, 'role' => 'partner', ...$data]);
    }

    public function test_manager_blocks_and_unblocks_a_partner(): void
    {
        $partner = User::factory()->create();
        $this->actingAs(User::factory()->create(['role' => 'manager']));

        $this->postJson('/api/v1/admin/users/'.$partner->public_id.'/ban')->assertOk();
        $this->assertNotNull($partner->fresh()->banned_at);
        $this->deleteJson('/api/v1/admin/users/'.$partner->public_id.'/ban')->assertOk();
        $this->assertNull($partner->fresh()->banned_at);
    }

    /** Sign-in matches accounts by phone, so a manager able to edit staff could take over an administrator. */
    public function test_manager_cannot_touch_staff_accounts(): void
    {
        $manager = User::factory()->create(['role' => 'manager']);
        $this->actingAs($manager);

        foreach ([User::factory()->create(['role' => 'admin']), User::factory()->create(['role' => 'storekeeper']), $manager] as $staff) {
            $this->patchJson('/api/v1/admin/users/'.$staff->public_id, ['first_name' => 'A', 'last_name' => 'B', 'phone' => '+998901110033'])->assertForbidden();
            $this->postJson('/api/v1/admin/users/'.$staff->public_id.'/ban')->assertForbidden();
            $this->deleteJson('/api/v1/admin/users/'.$staff->public_id.'/ban')->assertForbidden();
            $this->postJson('/api/v1/admin/users/'.$staff->public_id.'/impersonate')->assertForbidden();
        }
        $this->assertDatabaseMissing('users', ['phone' => '+998901110033']);
    }

    public function test_administrator_still_changes_roles(): void
    {
        $partner = User::factory()->create();
        $data = ['first_name' => 'Склад', 'last_name' => 'Ташкент', 'phone' => '+998901110044'];
        $this->actingAs(User::factory()->create(['role' => 'admin']));

        $this->patchJson('/api/v1/admin/users/'.$partner->public_id, $data)->assertUnprocessable()->assertJsonValidationErrors('role');
        $this->patchJson('/api/v1/admin/users/'.$partner->public_id, [...$data, 'role' => 'storekeeper'])->assertOk();
        $this->assertDatabaseHas('users', ['id' => $partner->id, 'role' => 'storekeeper']);
    }
}
