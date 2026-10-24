<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\MitiBroadcastStatus;
use App\Enums\MitiDeliveryStatus;
use App\Models\MitiBroadcast;
use App\Models\MitiBroadcastDelivery;
use App\Services\Miti\BroadcastService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

/**
 * Sends one batch of a broadcast, then queues the next batch a second later,
 * which keeps the bot under Telegram's ~30 messages per second.
 */
final class DeliverMitiBroadcast implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public readonly int $broadcastId) {}

    /** @return list<object> */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('miti-broadcast:'.$this->broadcastId))->releaseAfter(5)->expireAfter(600)];
    }

    public function handle(BroadcastService $broadcasts): void
    {
        $broadcast = MitiBroadcast::query()->find($this->broadcastId);
        if ($broadcast === null || in_array($broadcast->status, [MitiBroadcastStatus::Completed, MitiBroadcastStatus::Failed], true)) {
            return;
        }
        $broadcasts->prepare($broadcast);
        $broadcast->refresh();

        $retryAfter = null;
        $batch = MitiBroadcastDelivery::query()->with('subscriber')->where('broadcast_id', $broadcast->id)
            ->where('status', MitiDeliveryStatus::Pending)->orderBy('id')->limit(max(1, (int) config('miti.broadcasts.batch_size')))->get();
        foreach ($batch as $delivery) {
            $retryAfter = $broadcasts->deliver($broadcast, $delivery, $delivery->subscriber);
            if ($retryAfter !== null) {
                break;
            }
        }

        if ($broadcasts->refresh($broadcast)) {
            self::dispatch($broadcast->id)->delay(now()->addSeconds($retryAfter ?? 1));
        }
    }
}
