<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class HorizonBasicAuth
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->getUser();
        $pass = $request->getPassword();

        if ($user && $pass && 
            hash_equals(env('HORIZON_USER', ''), $user) && 
            hash_equals(env('HORIZON_PASSWORD', ''), $pass)) {
            return $next($request);
        }

        return response('Unauthorized.', 401, [
            'WWW-Authenticate' => 'Basic',
        ]);
    }
}