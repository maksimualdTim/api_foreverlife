<?php

declare(strict_types=1);

namespace App\Services\Miti\Bunny;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Files of downloadable materials. "bunny" is the private Bunny Storage zone
 * the legacy platform used (imported rows keep their paths there); any other
 * value is a Laravel disk. Files are never exposed by URL: downloads are
 * streamed through the API after the access check.
 */
final class MaterialStorage
{
    public const BUNNY = 'bunny';

    public function put(string $disk, string $path, UploadedFile $file): void
    {
        if ($disk !== self::BUNNY) {
            Storage::disk($disk)->putFileAs(dirname($path), $file, basename($path));

            return;
        }

        $stream = fopen($file->getRealPath(), 'rb');
        try {
            $response = Http::withHeaders(['AccessKey' => $this->accessKey(), 'Content-Type' => 'application/octet-stream'])
                ->connectTimeout(5)->timeout(600)->withBody($stream, 'application/octet-stream')->put($this->url($path));
        } catch (ConnectionException) {
            throw new RuntimeException('Bunny Storage is temporarily unavailable.');
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
        if (! $response->successful()) {
            throw new RuntimeException(sprintf('Bunny Storage rejected the upload (%d).', $response->status()));
        }
    }

    public function delete(string $disk, string $path): void
    {
        if ($disk !== self::BUNNY) {
            Storage::disk($disk)->delete($path);

            return;
        }

        try {
            $response = Http::withHeaders(['AccessKey' => $this->accessKey()])->connectTimeout(5)->timeout(30)->delete($this->url($path));
        } catch (ConnectionException) {
            throw new RuntimeException('Bunny Storage is temporarily unavailable.');
        }
        if (! $response->successful() && $response->status() !== 404) {
            throw new RuntimeException(sprintf('Bunny Storage rejected the deletion (%d).', $response->status()));
        }
    }

    public function exists(string $disk, string $path): bool
    {
        if ($disk !== self::BUNNY) {
            return Storage::disk($disk)->exists($path);
        }

        try {
            return Http::withHeaders(['AccessKey' => $this->accessKey()])->connectTimeout(5)->timeout(30)
                ->withOptions(['stream' => true])->get($this->url($path))->successful();
        } catch (ConnectionException) {
            return false;
        }
    }

    public function download(string $disk, string $path, string $filename, string $mime, int $size): StreamedResponse
    {
        $headers = [
            'Content-Type' => $mime !== '' ? $mime : 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
        ];
        if ($size > 0) {
            $headers['Content-Length'] = (string) $size;
        }

        if ($disk !== self::BUNNY) {
            return Storage::disk($disk)->download($path, $filename, $headers);
        }

        try {
            $upstream = Http::withHeaders(['AccessKey' => $this->accessKey()])->connectTimeout(5)->timeout(600)
                ->withOptions(['stream' => true])->get($this->url($path));
        } catch (ConnectionException) {
            throw new RuntimeException('Bunny Storage is temporarily unavailable.');
        }
        if (! $upstream->successful()) {
            throw new RuntimeException(sprintf('Bunny Storage refused the download (%d).', $upstream->status()));
        }
        $body = $upstream->toPsrResponse()->getBody();

        return response()->streamDownload(function () use ($body): void {
            while (! $body->eof()) {
                echo $body->read(1024 * 256);
                flush();
            }
        }, $filename, $headers);
    }

    private function url(string $path): string
    {
        $zone = trim((string) config('miti.bunny.storage.zone'), '/ ');
        if ($zone === '') {
            throw new RuntimeException('BUNNY_STORAGE_ZONE is not configured.');
        }
        $segments = array_map(rawurlencode(...), array_filter(explode('/', $path), fn (string $segment): bool => $segment !== '' && $segment !== '.' && $segment !== '..'));

        return rtrim((string) config('miti.bunny.storage.host'), '/').'/'.rawurlencode($zone).'/'.implode('/', $segments);
    }

    private function accessKey(): string
    {
        $key = (string) config('miti.bunny.storage.access_key');
        if ($key === '') {
            throw new RuntimeException('BUNNY_STORAGE_ACCESS_KEY is not configured.');
        }

        return $key;
    }
}
