<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Auth\ImpersonationService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** A manager signed in as a partner looks around but never moves the partner's money. */
final class EnsureFundsAreUnlocked
{
    public function __construct(private readonly ImpersonationService $impersonation) {}

    public function handle(Request $request, Closure $next): Response
    {
        abort_if($this->impersonation->locksFunds($request), 403, __('messages.impersonationFundsLocked'));

        return $next($request);
    }
}
