<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Request context of the JSON API shared by the Flutter app and the Next.js
 * frontend: JSON negotiation, bearer validation, language and private,
 * cookie-less responses.
 */
final class ApiContext
{
    /** @var list<string> */
    private const LOCALES = ['ru', 'uz', 'kk'];

    public function handle(Request $request, Closure $next): Response
    {
        $request->headers->set('Accept', 'application/json');

        if ($request->bearerToken() !== null) {
            // Resolve the token afresh for every request (long-running workers and tests reuse guards).
            Auth::forgetGuards();
        }

        $user = $request->user();

        if ($request->bearerToken() !== null && $user === null && ! $request->routeIs('auth.refresh', 'auth.logout')) {
            throw new AuthenticationException;
        }

        app()->setLocale($this->locale($request, $user?->locale));

        $response = $next($request);

        $response->headers->set('Cache-Control', 'private, no-store, max-age=0');
        $response->headers->set('Content-Language', app()->getLocale());
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->remove('Set-Cookie');

        return $response;
    }

    private function locale(Request $request, ?string $accountLocale): string
    {
        foreach ([
            $request->header('X-Locale'),
            $request->route('locale'),
            $accountLocale,
            $request->hasSession() ? $request->session()->get('locale') : null,
        ] as $locale) {
            if (is_string($locale) && in_array($locale, self::LOCALES, true)) {
                return $locale;
            }
        }

        return 'ru';
    }
}
