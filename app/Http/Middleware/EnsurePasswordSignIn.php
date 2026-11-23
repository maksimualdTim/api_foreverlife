<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Password sign-in, password recovery and the phone + code registration form
 * are switched off: accounts sign in with Telegram Login. The code is kept so
 * the registration form can come back (e.g. WhatsApp codes for KZ numbers)
 * by enabling auth.password_sign_in.
 */
final class EnsurePasswordSignIn
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless((bool) config('auth.password_sign_in'), 404);

        return $next($request);
    }
}
