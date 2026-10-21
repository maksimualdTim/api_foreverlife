<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\LedgerAccount;
use App\Models\User;
use App\Services\OfficeMaintenanceService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\InteractsWithApi;
use Tests\TestCase;

final class OfficeMaintenanceTest extends TestCase
{
    use InteractsWithApi;
    use LazilyRefreshDatabase;

    public function test_office_is_unlocked_by_default_and_uses_the_default_message(): void
    {
        $this->signIn(User::factory()->create());
        $maintenance = app(OfficeMaintenanceService::class);

        $this->api('GET', '/dashboard')->assertOk();
        $this->api('GET', '/maintenance')->assertExactJson(['enabled' => false, 'message' => null]);
        $this->assertFalse($maintenance->isEnabled());
        $this->assertSame(OfficeMaintenanceService::DEFAULT_MESSAGE, $maintenance->message());
        $this->assertDatabaseHas('payment_settings', [
            'id' => 1,
            'office_maintenance_enabled' => false,
            'office_maintenance_message' => OfficeMaintenanceService::DEFAULT_MESSAGE,
        ]);
    }

    public function test_admin_can_enable_maintenance_and_save_a_custom_message(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $message = 'Ведутся технические работы, попробуйте позже.';
        $this->signIn($admin);

        $this->api('PATCH', '/admin/settings/maintenance', ['enabled' => true, 'message' => $message, 'unexpected' => 'ignored'])
            ->assertOk()->assertJsonPath('settings.enabled', true)->assertJsonPath('settings.message', $message);

        $this->assertDatabaseHas('payment_settings', [
            'id' => 1,
            'office_maintenance_enabled' => true,
            'office_maintenance_message' => $message,
            'updated_by_user_id' => $admin->id,
        ]);
        $this->assertTrue(app(OfficeMaintenanceService::class)->isEnabled());
    }

    public function test_admin_can_disable_maintenance(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        app(OfficeMaintenanceService::class)->enable($admin->id);
        $this->signIn($admin);

        $this->api('PATCH', '/admin/settings/maintenance', ['enabled' => false, 'message' => OfficeMaintenanceService::DEFAULT_MESSAGE])
            ->assertOk()->assertJsonPath('settings.enabled', false);

        $this->assertDatabaseHas('payment_settings', [
            'id' => 1,
            'office_maintenance_enabled' => false,
            'updated_by_user_id' => $admin->id,
        ]);
    }

    public function test_empty_message_falls_back_to_the_default(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        app(OfficeMaintenanceService::class)->updateConfiguration(true, '', $admin->id);

        $this->api('GET', '/maintenance')->assertExactJson(['enabled' => true, 'message' => OfficeMaintenanceService::DEFAULT_MESSAGE]);
    }

    public function test_maintenance_message_is_returned_as_plain_data(): void
    {
        $message = '<script>alert("unsafe")</script>';
        app(OfficeMaintenanceService::class)->updateConfiguration(true, $message);

        $this->api('GET', '/maintenance')->assertOk()->assertHeader('Content-Type', 'application/json')->assertJsonPath('message', $message);
    }

    public function test_admin_settings_display_the_current_maintenance_configuration(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $message = 'Кабинет снова откроется через некоторое время.';
        app(OfficeMaintenanceService::class)->updateConfiguration(true, $message, $admin->id);
        $this->signIn($admin);

        $this->api('GET', '/admin/settings/maintenance')
            ->assertOk()->assertJsonPath('settings.enabled', true)->assertJsonPath('settings.message', $message);
    }

    #[DataProvider('nonAdminRoles')]
    public function test_non_admin_roles_cannot_access_office_while_maintenance_is_enabled(string $role): void
    {
        app(OfficeMaintenanceService::class)->enable();
        $this->signIn(User::factory()->create(['role' => $role]));

        $this->api('GET', '/dashboard')->assertServiceUnavailable()->assertJsonPath('code', 'office_maintenance');
    }

    /** @return array<string, array{string}> */
    public static function nonAdminRoles(): array
    {
        return [
            'partner' => ['partner'],
            'manager' => ['manager'],
            'accountant' => ['accountant'],
            'storekeeper' => ['storekeeper'],
        ];
    }

    public function test_office_operations_answer_503_with_the_notice(): void
    {
        $message = 'Офис закрыт на обслуживание.';
        app(OfficeMaintenanceService::class)->updateConfiguration(true, $message);
        $this->signIn(User::factory()->create());

        $this->api('POST', '/balance/transfers', [])->assertServiceUnavailable()->assertJsonPath('message', $message);
        $this->api('GET', '/transactions')->assertServiceUnavailable();
        $this->api('GET', '/ru/cart')->assertServiceUnavailable();
        $this->api('GET', '/maintenance')->assertOk()->assertJsonPath('message', $message);
    }

    public function test_admin_bypasses_maintenance_for_office_admin_settings_and_office_api(): void
    {
        app(OfficeMaintenanceService::class)->enable();
        $admin = User::factory()->create(['role' => 'admin']);
        $this->signIn($admin);

        $this->api('GET', '/dashboard')->assertOk();
        $this->api('GET', '/admin/settings/maintenance')->assertOk();

        LedgerAccount::query()->create([
            'user_id' => $admin->id,
            'type' => 'user',
            'asset_code' => 'BALANCE',
        ]);

        $this->api('GET', '/transactions')->assertOk();
    }

    public function test_maintenance_does_not_block_public_login_or_logout(): void
    {
        app(OfficeMaintenanceService::class)->enable();
        $user = User::factory()->create();

        $login = $this->api('POST', '/login', ['phone' => $user->phone, 'password' => 'password'])->assertOk();
        $this->useTokensFrom($login);

        $this->api('POST', '/auth/logout', ['refresh_token' => $login->json('refresh_token')])->assertOk();
        $this->api('GET', '/session')->assertUnauthorized();
        $this->api('GET', '/catalog')->assertUnauthorized();
        $this->withoutToken();
        $this->api('GET', '/catalog')->assertOk();
    }

    public function test_non_admin_cannot_view_or_change_maintenance_settings(): void
    {
        $this->signIn(User::factory()->create(['role' => 'manager']));

        $this->api('GET', '/admin/settings/maintenance')->assertForbidden();
        $this->api('PATCH', '/admin/settings/maintenance', ['enabled' => true, 'message' => 'forged'])->assertForbidden();

        $this->assertDatabaseHas('payment_settings', [
            'id' => 1,
            'office_maintenance_enabled' => false,
        ]);
    }

    public function test_maintenance_message_validation_rejects_text_over_two_thousand_characters(): void
    {
        $this->signIn(User::factory()->create(['role' => 'admin']));

        $this->api('PATCH', '/admin/settings/maintenance', ['enabled' => true, 'message' => str_repeat('x', 2001)])
            ->assertUnprocessable()->assertJsonValidationErrors('message');

        $this->assertDatabaseHas('payment_settings', [
            'id' => 1,
            'office_maintenance_enabled' => false,
            'office_maintenance_message' => OfficeMaintenanceService::DEFAULT_MESSAGE,
        ]);
    }
}
