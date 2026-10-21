<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Sign-in, registration and recovery operations are for signed-out clients only. */
final class EnsureGuest
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user() !== null) {
            return response()->json([
                'message' => __('messages.alreadyAuthenticated'),
                'code' => 'already_authenticated',
            ], 409);
        }

        return $next($request);
    }
}
