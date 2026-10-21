<?php

declare(strict_types=1);

namespace Tests\Feature\Services\Auth;

use App\Enums\LoginResult;
use App\Models\User;
use App\Services\Auth\LoginService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class LoginServiceTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_only_accounts_whose_password_matches_are_available_for_branch_login(): void
    {
        $uz = User::factory()->create(['phone' => '+998901234567', 'market' => 'UZ']);
        User::factory()->create(['phone' => $uz->phone, 'market' => 'KZ', 'password' => 'different-password']);
        $attempt = app(LoginService::class)->login($uz->phone, 'password');
        $this->assertSame(LoginResult::Success, $attempt->result);
        $this->assertSame($uz->id, $attempt->user?->id);
    }

    public function test_matching_active_branches_require_selection_without_authenticating(): void
    {
        $uz = User::factory()->create(['phone' => '+998901234567', 'market' => 'UZ']);
        $kz = User::factory()->create(['phone' => $uz->phone, 'market' => 'KZ']);
        $attempt = app(LoginService::class)->login($uz->phone, 'password');
        $this->assertSame(LoginResult::BranchSelectionRequired, $attempt->result);
        $this->assertSame([$uz->id, $kz->id], array_map(fn (User $user): int => $user->id, $attempt->branchUsers));
        $this->assertNull($attempt->user);
    }

    #[TestWith(['blocked', LoginResult::AccountBlocked])]
    #[TestWith(['pending', LoginResult::AccountNotActive])]
    public function test_rejects_partner_status_for_initial_and_selected_login(string $status, LoginResult $expected): void
    {
        $user = User::factory()->create(['status' => $status]);
        $service = app(LoginService::class);
        $this->assertSame($expected, $service->login($user->phone, 'password')->result);
        $this->assertSame($expected, $service->loginSelectedPartner($user->id)->result);
    }

    public function test_wrong_password_does_not_reveal_account_status(): void
    {
        $user = User::factory()->create(['status' => 'blocked']);
        $this->assertSame(LoginResult::InvalidCredentials, app(LoginService::class)->login($user->phone, 'wrong')->result);
    }

    #[TestWith(['admin'])]
    #[TestWith(['manager'])]
    #[TestWith(['accountant'])]
    #[TestWith(['storekeeper'])]
    public function test_verified_staff_has_priority_and_cannot_use_partner_selection(string $role): void
    {
        $staff = User::factory()->create(['phone' => '+998901234567', 'role' => $role]);
        User::factory()->create(['phone' => $staff->phone, 'market' => 'KZ']);
        $service = app(LoginService::class);
        $attempt = $service->login($staff->phone, 'password');
        $this->assertSame(LoginResult::Success, $attempt->result);
        $this->assertSame($staff->id, $attempt->user?->id);
        $this->assertSame(LoginResult::InvalidCredentials, $service->loginSelectedPartner($staff->id)->result);
    }

    public function test_upgrades_legacy_hash_only_after_successful_password_verification(): void
    {
        config(['legacy.ucms_pepper' => 'test-pepper']);
        $user = User::factory()->create();
        $legacy = '$legacy$'.md5('test-pepper'.md5('legacy-password').md5('test-pepper').'test-pepper');
        DB::table('users')->where('id', $user->id)->update(['password' => $legacy]);
        $service = app(LoginService::class);
        $this->assertSame(LoginResult::InvalidCredentials, $service->login($user->phone, 'wrong')->result);
        $this->assertSame($legacy, $user->fresh()->password);
        $this->assertSame(LoginResult::Success, $service->login($user->phone, 'legacy-password')->result);
        $this->assertTrue(Hash::check('legacy-password', $user->fresh()->password));
    }
}
