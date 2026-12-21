<?php

use App\Http\Middleware\ApiContext;
use App\Http\Middleware\EnsureAdmin;
use App\Http\Middleware\EnsureFundsAreUnlocked;
use App\Http\Middleware\EnsureGuest;
use App\Http\Middleware\EnsureOfficeIsAvailable;
use App\Http\Middleware\EnsurePasswordSignIn;
use App\Http\Middleware\FlowSession;
use App\Http\Middleware\HorizonBasicAuth;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        /*
         * The Next.js frontend (and any edge proxy) forwards the visitor's
         * address; only the configured proxies are trusted with it.
         */
        $middleware->trustProxies(at: array_values(array_filter(array_map('trim', explode(',', (string) env('TRUSTED_PROXIES', '127.0.0.1,::1'))))));

        $middleware->prependToPriorityList(AuthenticatesRequests::class, ApiContext::class);

        $middleware->alias([
            'admin' => EnsureAdmin::class,
            'office-available' => EnsureOfficeIsAvailable::class,
            'funds-unlocked' => EnsureFundsAreUnlocked::class,
            'guest' => EnsureGuest::class,
            'password-sign-in' => EnsurePasswordSignIn::class,
            'flow' => FlowSession::class,
            'api.context' => ApiContext::class,
            'horizon.basic' => HorizonBasicAuth::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(fn (Request $request): bool => true);

        $exceptions->respond(function (Response $response): Response {
            if (request()->is('api/v1/*') && $response->getStatusCode() >= 500 && $response->getStatusCode() !== 503) {
                return response()->json(['message' => __('Server Error')], $response->getStatusCode());
            }

            return $response;
        });
    })
    ->create();
