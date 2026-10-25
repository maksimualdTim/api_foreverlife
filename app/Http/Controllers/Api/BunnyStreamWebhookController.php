<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\MitiVideo;
use App\Services\Miti\Bunny\BunnyStreamClient;
use App\Services\Miti\VideoAdminService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Bunny Stream encoding events: refreshes the video's status, duration and thumbnail. */
final class BunnyStreamWebhookController extends Controller
{
    public function __invoke(Request $request, BunnyStreamClient $stream, VideoAdminService $videos): Response
    {
        $body = $request->getContent();
        abort_unless($stream->webhookSignatureIsValid(
            $body,
            $request->header('X-BunnyStream-Signature-Version'),
            $request->header('X-BunnyStream-Signature-Algorithm'),
            $request->header('X-BunnyStream-Signature'),
        ), 401);

        $guid = $request->input('VideoGuid');
        abort_unless(is_string($guid) && $guid !== '', 400);

        $video = MitiVideo::withTrashed()->where('bunny_video_id', trim($guid))->first();
        if ($video !== null && ! $video->trashed()) {
            $videos->sync($video);
        }

        return response()->noContent();
    }
}
