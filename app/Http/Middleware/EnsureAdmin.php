<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Enums\UserRole;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EnsureAdmin
{
    public function handle(
        Request $request,
        Closure $next,
    ): Response {
        $user = $request->user();

        abort_unless(
            $user !== null && $user->role === UserRole::Admin,
            403,
        );

        return $next($request);
    }
}
