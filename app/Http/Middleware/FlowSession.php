<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Crypt;

/**
 * Header-only workflow state (Telegram verification, pending registration,
 * branch selection, recovery, shopping intent and preferences), carried by the
 * encrypted X-Flow-Token header. Never authenticates a user: the Flutter app
 * stores the header value, the Next.js frontend keeps it in an HttpOnly cookie.
 */
final class FlowSession extends StartSession
{
    public function getSession($request)
    {
        $session = $this->manager->driver();
        $id = null;
        if ($flow = $request->header('X-Flow-Token')) {
            try {
                $payload = Crypt::decryptString($flow);
                $id = str_starts_with($payload, 'mobile-flow:') ? substr($payload, 12) : null;
            } catch (DecryptException) {
                // Invalid flow tokens start a new anonymous flow.
            }
        }
        if ($id !== $session->getId()) {
            $session->flush();
        }
        $session->setId($id);

        return $session;
    }

    protected function addCookieToResponse($response, $session): void
    {
        $response->headers->set('X-Flow-Token', Crypt::encryptString('mobile-flow:'.$session->getId()));
    }
}
