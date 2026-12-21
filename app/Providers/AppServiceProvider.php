<?php

namespace App\Providers;

use App\Enums\UserRole;
use App\Models\User;
use App\Services\Auth\MobileTokenService;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        /*
         * The bearer token authenticates the request; the token record is kept
         * on the request for impersonation and password-change checks.
         */
        Auth::viaRequest('access-token', function (Request $request): ?User {
            $tokens = app(MobileTokenService::class);
            $record = $tokens->access($request->bearerToken());
            $user = $record === null ? null : $tokens->user($record);
            if ($user !== null) {
                $request->attributes->set('access_token', $record);
            }

            return $user;
        });

        // MITI content and broadcasts: administrators and managers, as in the legacy dashboard.
        Gate::define('manage-miti', fn (User $user): bool => in_array($user->role, [UserRole::Admin, UserRole::Manager], true) && $user->banned_at === null);

        // Partner gifts: administrators and managers, as in the legacy dashboard.
        Gate::define('manage-gifts', fn (User $user): bool => in_array($user->role, [UserRole::Admin, UserRole::Manager], true) && $user->banned_at === null);

        // Users section: managers work with partner accounts only. Accounts are matched by phone at sign-in,
        // so editing a staff account would hand over its role.
        Gate::define('manage-users', fn (User $user): bool => in_array($user->role, [UserRole::Admin, UserRole::Manager], true) && $user->banned_at === null);
        Gate::define('manage-user', fn (User $user, User $target): bool => $user->banned_at === null
            && ($user->role === UserRole::Admin || ($user->role === UserRole::Manager && $target->isPartner())));
        Gate::define('change-user-role', fn (User $user): bool => $user->role === UserRole::Admin && $user->banned_at === null);

        // «Статус пользователя»: administrators and managers, as in the legacy dashboard.
        Gate::define('view-rank-report', fn (User $user): bool => in_array($user->role, [UserRole::Admin, UserRole::Manager], true) && $user->banned_at === null);

        // Shop orders: administrators and storekeepers.
        Gate::define('manage-orders', fn (User $user): bool => in_array($user->role, [UserRole::Admin, UserRole::Storekeeper], true) && $user->banned_at === null);

        RateLimiter::for('auth-flows', function (Request $request): Limit {
            $route = $request->route()?->getName();
            $attempts = in_array($route, ['auth.login', 'auth.register.verify', 'auth.password.verify'], true) ? 10 : 5;

            return Limit::perMinute($attempts)->by($route.'|'.($request->user()?->id ?? $request->ip()));
        });
    }
}
