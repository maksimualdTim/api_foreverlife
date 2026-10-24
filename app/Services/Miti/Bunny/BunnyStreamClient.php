<?php

declare(strict_types=1);

namespace App\Services\Miti\Bunny;

use App\Enums\MitiVideoStatus;
use DateTimeInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Bunny Stream: one collection per video category, direct browser uploads
 * over TUS, and an embed player protected by token authentication.
 */
final class BunnyStreamClient
{
    public function createCollection(string $name): string
    {
        $guid = $this->send('post', '/collections', ['name' => $name])->json('guid');
        if (! is_string($guid) || $guid === '') {
            throw new RuntimeException('Bunny did not return a collection id.');
        }

        return $guid;
    }

    public function updateCollection(string $collectionId, string $name): void
    {
        $this->send('post', '/collections/'.rawurlencode($collectionId), ['name' => $name]);
    }

    public function deleteCollection(string $collectionId): void
    {
        $this->send('delete', '/collections/'.rawurlencode($collectionId), notFoundIsOk: true);
    }

    public function createVideo(string $title, ?string $collectionId): string
    {
        $guid = $this->send('post', '/videos', array_filter(['title' => $title, 'collectionId' => $collectionId]))->json('guid');
        if (! is_string($guid) || $guid === '') {
            throw new RuntimeException('Bunny did not return a video id.');
        }

        return $guid;
    }

    /** @return array{status: MitiVideoStatus, duration_seconds: int, thumbnail_url: ?string} */
    public function video(string $videoId): array
    {
        $video = $this->send('get', '/videos/'.rawurlencode($videoId))->json();
        $thumbnail = is_string($video['thumbnailUrl'] ?? null) && $video['thumbnailUrl'] !== '' ? $video['thumbnailUrl'] : null;
        $cdn = trim((string) config('miti.bunny.stream.cdn_hostname'), '/ ');
        if ($thumbnail === null && $cdn !== '' && is_string($video['thumbnailFileName'] ?? null) && $video['thumbnailFileName'] !== '') {
            $thumbnail = 'https://'.preg_replace('#^https?://#', '', $cdn).'/'.rawurlencode($videoId).'/'.rawurlencode($video['thumbnailFileName']);
        }

        return [
            'status' => MitiVideoStatus::fromBunny((int) ($video['status'] ?? 2)),
            'duration_seconds' => max(0, (int) ($video['length'] ?? 0)),
            'thumbnail_url' => $thumbnail,
        ];
    }

    public function updateVideo(string $videoId, string $title, ?string $collectionId): void
    {
        $this->send('post', '/videos/'.rawurlencode($videoId), array_filter(['title' => $title, 'collectionId' => $collectionId]));
    }

    public function deleteVideo(string $videoId): void
    {
        $this->send('delete', '/videos/'.rawurlencode($videoId), notFoundIsOk: true);
    }

    /**
     * Pre-signed TUS headers: the browser uploads straight to Bunny and never
     * sees the API key.
     *
     * @return array{endpoint: string, authorization_signature: string, authorization_expire: int, library_id: string, video_id: string}
     */
    public function uploadCredentials(string $videoId, DateTimeInterface $expiresAt): array
    {
        $library = $this->libraryId();
        $expire = $expiresAt->getTimestamp();

        return [
            'endpoint' => rtrim((string) config('miti.bunny.stream.api_url'), '/').'/tusupload',
            'authorization_signature' => hash('sha256', $library.$this->apiKey().$expire.$videoId),
            'authorization_expire' => $expire,
            'library_id' => $library,
            'video_id' => $videoId,
        ];
    }

    /** A player URL that Bunny refuses after $expiresAt (embed token authentication). */
    public function signedEmbedUrl(string $videoId, DateTimeInterface $expiresAt): string
    {
        $key = (string) config('miti.bunny.stream.embed_token_key');
        if ($key === '') {
            throw new RuntimeException('BUNNY_STREAM_EMBED_TOKEN_KEY is not configured.');
        }
        $expires = $expiresAt->getTimestamp();

        return rtrim((string) config('miti.bunny.stream.player_url'), '/').'/embed/'.$this->libraryId().'/'.rawurlencode($videoId).'?'.http_build_query([
            'token' => hash('sha256', $key.$videoId.$expires),
            'expires' => $expires,
            'preload' => 'true',
            'playsinline' => 'true',
            'showSpeed' => 'true',
            'rememberPosition' => 'false',
        ]);
    }

    /** Bunny signs webhooks with HMAC-SHA256 of the raw body (signature version v1). */
    public function webhookSignatureIsValid(string $body, ?string $version, ?string $algorithm, ?string $signature): bool
    {
        $secret = (string) config('miti.bunny.stream.webhook_secret');

        return $secret !== '' && $version === 'v1' && $algorithm === 'hmac-sha256' && is_string($signature)
            && hash_equals(hash_hmac('sha256', $body, $secret), strtolower(trim($signature)));
    }

    public function libraryId(): string
    {
        $library = trim((string) config('miti.bunny.stream.library_id'));
        if (! ctype_digit($library)) {
            throw new RuntimeException('BUNNY_STREAM_LIBRARY_ID is not configured.');
        }

        return $library;
    }

    /** @param array<string, mixed> $payload */
    private function send(string $method, string $path, array $payload = [], bool $notFoundIsOk = false): Response
    {
        try {
            $response = $this->http()->{$method}('/library/'.$this->libraryId().$path, $method === 'get' ? null : $payload);
        } catch (ConnectionException) {
            throw new RuntimeException('Bunny Stream is temporarily unavailable.');
        }
        if ($notFoundIsOk && $response->status() === 404) {
            return $response;
        }
        if (! $response->successful()) {
            throw new RuntimeException(sprintf('Bunny Stream rejected %s %s (%d).', strtoupper($method), $path, $response->status()));
        }

        return $response;
    }

    private function http(): PendingRequest
    {
        return Http::baseUrl(rtrim((string) config('miti.bunny.stream.api_url'), '/'))
            ->withHeaders(['AccessKey' => $this->apiKey()])
            ->acceptJson()->asJson()->connectTimeout(5)->timeout(20);
    }

    private function apiKey(): string
    {
        $key = (string) config('miti.bunny.stream.api_key');
        if ($key === '') {
            throw new RuntimeException('BUNNY_STREAM_API_KEY is not configured.');
        }

        return $key;
    }
}
