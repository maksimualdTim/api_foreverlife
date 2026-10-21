<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Payments\PaymeProtocolService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PaymeMerchantController extends Controller
{
    public function __invoke(Request $request, PaymeProtocolService $protocol): JsonResponse
    {
        $payload = json_decode($request->getContent(), true);

        return response()->json(
            $protocol->handle(
                is_array($payload) ? $payload : [],
                $this->authorized($request),
            ),
        );
    }

    private function authorized(Request $request): bool
    {
        $authorization = $request->header('Authorization');

        if (! is_string($authorization) || preg_match('/^Basic\s+(\S+)$/i', trim($authorization), $matches) !== 1) {
            return false;
        }

        $credentials = base64_decode($matches[1], true);
        $key = config('services.payme.key');
        $login = config('services.payme.login', 'Paycom');

        if (! is_string($credentials) || ! is_string($key) || $key === '' || ! is_string($login)) {
            return false;
        }

        return hash_equals($login.':'.$key, $credentials);
    }
}
