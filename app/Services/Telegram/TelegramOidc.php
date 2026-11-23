<?php

declare(strict_types=1);

namespace App\Services\Telegram;

use App\Services\Auth\PhoneNormalizer;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Throwable;

/**
 * Telegram Login over OpenID Connect (authorization code flow with PKCE).
 * The code is exchanged server-side with the bot's client secret, and the ID
 * token is verified against Telegram's published keys. Only the verified
 * phone number identifies an account; the Telegram user id is kept for the
 * bot (notifications, broadcasts). ID tokens must be signed with RS256 (the
 * BotFather default).
 *
 * @see https://core.telegram.org/bots/telegram-login
 */
final class TelegramOidc
{
    public const ISSUER = 'https://oauth.telegram.org';

    private const AUTHORIZE_URL = 'https://oauth.telegram.org/auth';

    private const TOKEN_URL = 'https://oauth.telegram.org/token';

    private const JWKS_URL = 'https://oauth.telegram.org/.well-known/jwks.json';

    private const JWKS_CACHE_KEY = 'telegram-oidc:jwks';

    public function __construct(private readonly PhoneNormalizer $phones) {}

    public function configured(): bool
    {
        return $this->clientId() !== '' && $this->clientSecret() !== '' && $this->redirectUri() !== '';
    }

    /**
     * @return array{state: string, verifier: string, nonce: string}
     */
    public function newRequest(): array
    {
        return ['state' => $this->random(), 'verifier' => $this->random(48), 'nonce' => $this->random()];
    }

    /** @param array{state: string, verifier: string, nonce: string} $request */
    public function authorizationUrl(array $request): string
    {
        return self::AUTHORIZE_URL.'?'.http_build_query([
            'client_id' => $this->clientId(),
            'redirect_uri' => $this->redirectUri(),
            'response_type' => 'code',
            'scope' => 'openid profile phone telegram:bot_access',
            'state' => $request['state'],
            'nonce' => $request['nonce'],
            'code_challenge' => $this->base64Url(hash('sha256', $request['verifier'], true)),
            'code_challenge_method' => 'S256',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Exchanges the authorization code and returns the verified identity.
     *
     * @param  array{state: string, verifier: string, nonce: string}  $request
     * @return array{id: int, phone: string, username: ?string, first_name: ?string, last_name: ?string}
     */
    public function exchange(string $code, array $request): array
    {
        try {
            $response = Http::asForm()->acceptJson()->timeout(10)
                ->withBasicAuth($this->clientId(), $this->clientSecret())
                ->post(self::TOKEN_URL, [
                    'grant_type' => 'authorization_code',
                    'code' => $code,
                    'redirect_uri' => $this->redirectUri(),
                    'client_id' => $this->clientId(),
                    'code_verifier' => $request['verifier'],
                ]);
        } catch (ConnectionException) {
            $this->fail('telegramLoginUnavailable');
        }

        $idToken = $response->json('id_token');
        if (! $response->successful() || ! is_string($idToken) || $idToken === '') {
            report(new TelegramApiException('Telegram Login token exchange failed: HTTP '.$response->status()));
            $this->fail();
        }

        return $this->identity($this->decode($idToken), $request['nonce']);
    }

    /**
     * Verifies the RS256 signature and the token lifetime.
     *
     * @return array<string, mixed>
     */
    private function decode(string $idToken): array
    {
        $parts = explode('.', $idToken);
        if (count($parts) !== 3) {
            $this->fail();
        }
        [$encodedHeader, $encodedClaims, $encodedSignature] = $parts;
        $header = json_decode($this->base64UrlDecode($encodedHeader), true);
        $claims = json_decode($this->base64UrlDecode($encodedClaims), true);
        if (! is_array($header) || ! is_array($claims) || ($header['alg'] ?? null) !== 'RS256') {
            $this->fail();
        }

        $kid = is_string($header['kid'] ?? null) ? $header['kid'] : null;
        $key = $this->publicKey($kid, refresh: false) ?? $this->publicKey($kid, refresh: true);
        $signature = $this->base64UrlDecode($encodedSignature);
        if ($key === null || openssl_verify($encodedHeader.'.'.$encodedClaims, $signature, $key, OPENSSL_ALGO_SHA256) !== 1) {
            $this->fail();
        }

        $leeway = 60;
        $expiresAt = $claims['exp'] ?? null;
        $issuedAt = $claims['iat'] ?? null;
        if (! is_numeric($expiresAt) || (int) $expiresAt < time() - $leeway
            || (is_numeric($issuedAt) && (int) $issuedAt > time() + $leeway)) {
            $this->fail();
        }

        return $claims;
    }

    /** The PEM public key of the JWK with this id; a rotated key set is fetched again once. */
    private function publicKey(?string $kid, bool $refresh): ?string
    {
        if ($refresh) {
            Cache::forget(self::JWKS_CACHE_KEY);
        }
        foreach ($this->keys()['keys'] as $jwk) {
            if (! is_array($jwk) || ($jwk['kty'] ?? null) !== 'RSA' || ! is_string($jwk['n'] ?? null) || ! is_string($jwk['e'] ?? null)
                || (isset($jwk['use']) && $jwk['use'] !== 'sig') || ($kid !== null && ($jwk['kid'] ?? null) !== $kid)) {
                continue;
            }

            return $this->rsaPem($this->base64UrlDecode($jwk['n']), $this->base64UrlDecode($jwk['e']));
        }

        return null;
    }

    /** DER SubjectPublicKeyInfo (rsaEncryption) for a modulus and exponent, as PEM. */
    private function rsaPem(string $modulus, string $exponent): string
    {
        $integer = fn (string $bytes): string => $this->der("\x02", (ord($bytes[0] ?? "\0") > 0x7F ? "\0" : '').$bytes);
        $rsaPublicKey = $this->der("\x30", $integer($modulus).$integer($exponent));
        $algorithm = $this->der("\x30", "\x06\x09\x2A\x86\x48\x86\xF7\x0D\x01\x01\x01\x05\x00");
        $spki = $this->der("\x30", $algorithm.$this->der("\x03", "\0".$rsaPublicKey));

        return "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($spki), 64, "\n")."-----END PUBLIC KEY-----\n";
    }

    private function der(string $tag, string $content): string
    {
        $length = strlen($content);
        if ($length < 0x80) {
            return $tag.chr($length).$content;
        }
        $bytes = ltrim(pack('N', $length), "\0");

        return $tag.chr(0x80 | strlen($bytes)).$bytes.$content;
    }

    /**
     * @param  array<string, mixed>  $claims
     * @return array{id: int, phone: string, username: ?string, first_name: ?string, last_name: ?string}
     */
    private function identity(array $claims, string $nonce): array
    {
        $audience = $claims['aud'] ?? null;
        $audiences = is_array($audience) ? $audience : [$audience];
        if (($claims['iss'] ?? null) !== self::ISSUER
            || ! in_array($this->clientId(), array_map(fn (mixed $value): string => (string) $value, $audiences), true)
            || (isset($claims['nonce']) && ! hash_equals($nonce, (string) $claims['nonce']))) {
            $this->fail();
        }

        $id = $claims['id'] ?? null;
        $id = is_numeric($id) ? (int) $id : 0;
        if ($id <= 0) {
            $this->fail();
        }

        $rawPhone = $claims['phone_number'] ?? null;
        if (! is_string($rawPhone) || $rawPhone === '' || ($claims['phone_number_verified'] ?? true) === false) {
            $this->fail('telegramLoginPhoneRequired');
        }
        try {
            // Telegram sends the number without "+" (e.g. "998901234567").
            $phone = $this->phones->normalize('+'.ltrim(trim($rawPhone), '+'));
        } catch (InvalidArgumentException) {
            $this->fail('telegramLoginPhoneInvalid');
        }

        $string = fn (string $key, int $max): ?string => is_string($claims[$key] ?? null) && trim($claims[$key]) !== ''
            ? mb_substr(trim($claims[$key]), 0, $max) : null;

        return [
            'id' => $id,
            'phone' => $phone,
            'username' => $string('preferred_username', 255),
            'first_name' => $string('given_name', 50) ?? $string('name', 50),
            'last_name' => $string('family_name', 50),
        ];
    }

    /** @return array<string, mixed> */
    private function keys(): array
    {
        /** @var array{keys: list<mixed>} */
        return Cache::remember(self::JWKS_CACHE_KEY, now()->addHours(6), function (): array {
            try {
                $keys = Http::acceptJson()->timeout(10)->get(self::JWKS_URL)->throw()->json();
            } catch (Throwable) {
                $this->fail('telegramLoginUnavailable');
            }
            if (! is_array($keys) || ! is_array($keys['keys'] ?? null)) {
                $this->fail('telegramLoginUnavailable');
            }

            return $keys;
        });
    }

    private function clientId(): string
    {
        return (string) config('services.telegram.login.client_id');
    }

    private function clientSecret(): string
    {
        return (string) config('services.telegram.login.client_secret');
    }

    private function redirectUri(): string
    {
        return (string) config('services.telegram.login.redirect_uri');
    }

    private function random(int $bytes = 32): string
    {
        return $this->base64Url(random_bytes($bytes));
    }

    private function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private function base64UrlDecode(string $value): string
    {
        $decoded = base64_decode(strtr($value, '-_', '+/'), true);

        return $decoded === false ? '' : $decoded;
    }

    private function fail(string $key = 'telegramLoginFailed'): never
    {
        throw ValidationException::withMessages(['telegram' => __('messages.'.$key)]);
    }
}
