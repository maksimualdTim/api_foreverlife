<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Services\Auth\MobileTokenService;
use App\Services\OfficeMaintenanceService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\InteractsWithApi;
use Tests\TestCase;

final class ImpersonationTest extends TestCase
{
    use InteractsWithApi;
    use LazilyRefreshDatabase;

    public function test_banned_user_tokens_stop_working_for_the_office(): void
    {
        $user = User::factory()->create();
        $this->signIn($user);
        $user->forceFill(['banned_at' => now()])->save();

        $this->api('GET', '/dashboard')->assertUnauthorized();
        $this->api('GET', '/session')->assertUnauthorized();
    }

    public function test_banned_user_cannot_use_protected_office_functionality(): void
    {
        $user = User::factory()->create();
        $this->signIn($user);
        $user->forceFill(['banned_at' => now()])->save();

        $this->api('POST', '/balance/transfers', ['recipient_id' => '1234567', 'amount' => '10'])->assertUnauthorized();
        $this->assertDatabaseCount('ledger_transactions', 0);
    }

    public function test_admin_can_view_banned_accounts_and_access_the_office_normally(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $banned = $this->bannedUser();
        $this->signIn($admin);

        $this->api('GET', '/dashboard')->assertOk();
        $this->api('GET', '/admin/users?ban=banned')->assertOk()
            ->assertJsonPath('users.data.0.id', $banned->public_id)
            ->assertJsonPath('users.data.0.isBanned', true);
    }

    public function test_admin_can_impersonate_a_normal_user_and_exit_to_admin(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $user = User::factory()->create();
        $this->signIn($admin);

        $impersonation = $this->api('POST', '/admin/users/'.$user->public_id.'/impersonate')
            ->assertOk()->assertJsonPath('status', 'impersonating')->assertJsonPath('user.id', $user->id);
        $this->assertTokensIssuedFor($impersonation, $user);
        $this->useTokensFrom($impersonation);

        $this->api('GET', '/session')->assertJsonPath('impersonation.active', true)
            ->assertJsonPath('impersonation.user.publicId', $user->public_id)->assertJsonPath('user.id', $user->id);
        $this->api('GET', '/dashboard')->assertOk();
        $this->api('GET', '/admin/users')->assertForbidden();

        $left = $this->api('POST', '/impersonation/leave')->assertOk()->assertJsonPath('user.id', $admin->id);
        $this->assertTokensIssuedFor($left, $admin);
        $this->api('GET', '/dashboard')->assertUnauthorized();
        $this->useTokensFrom($left);
        $this->api('GET', '/session')->assertJsonPath('impersonation.active', false)->assertJsonPath('user.id', $admin->id);
    }

    public function test_admin_can_impersonate_a_banned_user_and_return_to_admin(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $banned = $this->bannedUser();
        $this->signIn($admin);

        $this->useTokensFrom($this->api('POST', '/admin/users/'.$banned->public_id.'/impersonate')->assertOk());

        $this->api('GET', '/session')->assertJsonPath('impersonation.active', true)->assertJsonPath('user.id', $banned->id);
        $this->api('GET', '/dashboard')->assertOk();
        $this->assertNotNull($banned->fresh()->banned_at);

        $this->api('POST', '/impersonation/leave')->assertOk()->assertJsonPath('user.id', $admin->id);
    }

    public function test_impersonation_token_refresh_keeps_the_administrator(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $banned = $this->bannedUser();
        $this->signIn($admin);
        $pair = $this->api('POST', '/admin/users/'.$banned->public_id.'/impersonate')->json();

        $rotated = $this->postJson('/api/v1/auth/refresh', ['refresh_token' => $pair['refresh_token']])->assertOk()->json();

        $this->withToken($rotated['access_token']);
        $this->api('GET', '/session')->assertJsonPath('impersonation.active', true)->assertJsonPath('user.id', $banned->id);
        $this->api('POST', '/impersonation/leave')->assertOk()->assertJsonPath('user.id', $admin->id);
    }

    public function test_manager_views_a_partner_account_without_moving_money_and_returns(): void
    {
        $manager = User::factory()->create(['role' => 'manager']);
        $partner = User::factory()->create();
        $this->signIn($manager);

        $pair = $this->api('POST', '/admin/users/'.$partner->public_id.'/impersonate')->assertOk()->json();
        $this->withToken($this->postJson('/api/v1/auth/refresh', ['refresh_token' => $pair['refresh_token']])->assertOk()->json('access_token'));

        $this->api('GET', '/session')->assertJsonPath('user.id', $partner->id)->assertJsonPath('impersonation.active', true)->assertJsonPath('impersonation.fundsLocked', true);
        $this->api('GET', '/dashboard')->assertOk();
        $this->api('GET', '/orders')->assertOk();

        foreach (['/balance/transfers', '/balance/top-ups', '/ru/checkout'] as $uri) {
            $this->api('POST', $uri)->assertForbidden()->assertJsonPath('message', __('messages.impersonationFundsLocked'));
        }

        $left = $this->api('POST', '/impersonation/leave')->assertOk()->assertJsonPath('user.id', $manager->id);
        $this->useTokensFrom($left);
        $this->api('GET', '/admin/users')->assertOk();
    }

    public function test_administrator_and_partner_keep_access_to_money(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $partner = User::factory()->create();

        $this->signIn($partner);
        $this->api('GET', '/session')->assertJsonPath('impersonation.fundsLocked', false);
        $this->api('POST', '/balance/transfers')->assertUnprocessable();

        $this->signIn($admin);
        $this->useTokensFrom($this->api('POST', '/admin/users/'.$partner->public_id.'/impersonate')->assertOk());
        $this->api('GET', '/session')->assertJsonPath('impersonation.fundsLocked', false);
        $this->api('POST', '/balance/transfers')->assertUnprocessable();
    }

    /** Otherwise the token would turn into an ordinary partner session with the money unlocked. */
    public function test_manager_session_ends_with_the_role_or_once_the_partner_joins_the_staff(): void
    {
        $manager = User::factory()->create(['role' => 'manager']);
        $partner = User::factory()->create();
        $this->signIn($manager);
        $pair = $this->api('POST', '/admin/users/'.$partner->public_id.'/impersonate')->assertOk()->json();
        $this->withToken($pair['access_token']);

        $manager->forceFill(['role' => 'partner'])->save();
        $this->api('GET', '/dashboard')->assertUnauthorized();
        $this->postJson('/api/v1/auth/refresh', ['refresh_token' => $pair['refresh_token']])->assertUnauthorized();

        $manager->forceFill(['role' => 'manager'])->save();
        $this->api('GET', '/dashboard')->assertOk();

        $partner->forceFill(['role' => 'admin'])->save();
        $this->api('GET', '/admin/dashboard')->assertUnauthorized();
    }

    public function test_impersonation_ends_when_the_administrator_loses_the_role(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $banned = $this->bannedUser();
        $this->signIn($admin);
        $this->useTokensFrom($this->api('POST', '/admin/users/'.$banned->public_id.'/impersonate'));

        $admin->forceFill(['role' => 'storekeeper'])->save();

        $this->api('GET', '/dashboard')->assertUnauthorized();
    }

    public function test_admin_can_impersonate_a_banned_user_while_maintenance_is_enabled(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $banned = $this->bannedUser();
        app(OfficeMaintenanceService::class)->enable($admin->id);
        $this->signIn($admin);

        $this->useTokensFrom($this->api('POST', '/admin/users/'.$banned->public_id.'/impersonate')->assertOk());

        $this->api('GET', '/dashboard')->assertOk();
        $this->api('GET', '/profile')->assertOk()->assertJsonPath('user.id', $banned->id);
        $this->api('POST', '/impersonation/leave')->assertOk()->assertJsonPath('user.id', $admin->id);
    }

    public function test_admin_can_impersonate_a_normal_user_while_maintenance_is_enabled(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $user = User::factory()->create();
        app(OfficeMaintenanceService::class)->enable($admin->id);
        $this->signIn($admin);

        $this->useTokensFrom($this->api('POST', '/admin/users/'.$user->public_id.'/impersonate')->assertOk());

        $this->api('GET', '/dashboard')->assertOk();
        $this->api('POST', '/impersonation/leave')->assertOk()->assertJsonPath('user.id', $admin->id);
    }

    public function test_nested_or_self_impersonation_is_rejected(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $otherAdmin = User::factory()->create(['role' => 'admin']);
        $this->signIn($admin);

        $this->api('POST', '/admin/users/'.$admin->public_id.'/impersonate')->assertUnprocessable();
        $this->useTokensFrom($this->api('POST', '/admin/users/'.$otherAdmin->public_id.'/impersonate')->assertOk());
        $this->api('POST', '/admin/users/'.$admin->public_id.'/impersonate')->assertUnprocessable();
    }

    public function test_normal_user_cannot_start_or_forge_an_impersonation(): void
    {
        $user = User::factory()->create();
        $admin = User::factory()->create(['role' => 'admin']);
        $this->signIn($user);

        $this->api('POST', '/admin/users/'.$admin->public_id.'/impersonate', ['impersonator_id' => $admin->id])->assertForbidden();
        $this->api('POST', '/impersonation/leave')->assertUnprocessable();
        $this->api('GET', '/session')->assertJsonPath('impersonation.active', false);
    }

    public function test_a_token_naming_an_actor_without_access_does_not_unlock_a_banned_account(): void
    {
        $user = $this->bannedUser();
        $fakeActor = User::factory()->create(['role' => 'storekeeper']);
        $pair = app(MobileTokenService::class)->issue($user, impersonatorId: $fakeActor->id);

        $this->withToken($pair['access_token']);
        $this->api('GET', '/dashboard')->assertUnauthorized();
        $this->assertSame(1, DB::table('mobile_tokens')->count());
    }

    private function bannedUser(): User
    {
        $user = User::factory()->create();
        $user->forceFill(['banned_at' => now()])->save();

        return $user;
    }
}
