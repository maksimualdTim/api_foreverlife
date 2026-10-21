<?php

declare(strict_types=1);

namespace Tests\Feature\Services\Auth;

use App\Enums\ChangePasswordResult;
use App\Models\User;
use App\Services\Auth\ChangePasswordService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class ChangePasswordServiceTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_wrong_or_unchanged_password_does_not_rotate_hash_or_remember_token(): void
    {
        $user = User::factory()->create();
        $hash = $user->password;
        $token = $user->remember_token;
        $service = app(ChangePasswordService::class);
        $this->assertSame(ChangePasswordResult::InvalidCurrentPassword, $service->change($user, 'wrong', 'new-password'));
        $this->assertSame(ChangePasswordResult::PasswordSameAsCurrent, $service->change($user, 'password', 'password'));
        $this->assertSame($hash, $user->fresh()->password);
        $this->assertSame($token, $user->fresh()->remember_token);
    }

    public function test_change_accepts_legacy_password_and_rotates_remember_token(): void
    {
        config(['legacy.ucms_pepper' => 'test-pepper']);
        $user = User::factory()->create();
        DB::table('users')->where('id', $user->id)->update(['password' => '$legacy$'.md5('test-pepper'.md5('old-password').md5('test-pepper').'test-pepper')]);
        $token = $user->remember_token;
        $this->assertSame(ChangePasswordResult::Success, app(ChangePasswordService::class)->change($user->fresh(), 'old-password', 'new-password'));
        $this->assertTrue(Hash::check('new-password', $user->fresh()->password));
        $this->assertNotSame($token, $user->fresh()->remember_token);
    }
}
