<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\User;
use App\Services\Auth\MobileTokenService;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * Calls the v1 API like its clients do: JSON, a bearer token and the
 * X-Flow-Token header carried from one response to the next request.
 */
trait InteractsWithApi
{
    protected ?string $flowToken = null;

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $headers
     */
    protected function api(string $method, string $uri, array $data = [], array $headers = []): TestResponse
    {
        if ($this->flowToken !== null) {
            $headers['X-Flow-Token'] = $this->flowToken;
        }

        $response = $this->json($method, '/api/v1'.$uri, $data, $headers);

        $flow = $response->headers->get('X-Flow-Token');
        if (is_string($flow) && $flow !== '') {
            $this->flowToken = $flow;
        }

        return $response;
    }

    /** Data stored in the current workflow session. */
    protected function flowState(?string $key = null, mixed $default = null): mixed
    {
        if ($this->flowToken === null) {
            return $default;
        }

        $id = substr(Crypt::decryptString($this->flowToken), strlen('mobile-flow:'));
        $raw = $this->app['session']->driver()->getHandler()->read($id);
        $data = $raw === '' ? [] : (array) (json_decode($raw, true) ?? unserialize($raw));

        return $key === null ? $data : data_get($data, $key, $default);
    }

    /**
     * Starts a workflow session that already holds the given state.
     *
     * @param  array<string, mixed>  $data
     */
    protected function seedFlow(array $data): void
    {
        $id = Str::random(40);
        $this->app['session']->driver()->getHandler()->write($id, json_encode($data, JSON_THROW_ON_ERROR));
        $this->flowToken = Crypt::encryptString('mobile-flow:'.$id);
    }

    /** Forgets the workflow session, as a different device would start without it. */
    protected function startNewFlow(): void
    {
        $this->flowToken = null;
    }

    /** @return array<string, mixed> The token pair now sent with every request. */
    protected function signIn(User $user): array
    {
        $tokens = app(MobileTokenService::class)->issue($user);
        $this->withToken($tokens['access_token']);

        return $tokens;
    }

    /** Uses the token pair a response issued. */
    protected function useTokensFrom(TestResponse $response): void
    {
        $this->withToken((string) $response->json('access_token'));
    }

    protected function assertTokensIssuedFor(TestResponse $response, User $user): void
    {
        $response->assertJsonStructure(['access_token', 'refresh_token', 'expires_in', 'refresh_expires_in']);
        $this->assertDatabaseHas('mobile_tokens', [
            'user_id' => $user->id,
            'access_hash' => hash('sha256', (string) $response->json('access_token')),
        ]);
    }
}
