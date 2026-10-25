<?php

declare(strict_types=1);

namespace App\Services\Miti;

use App\Enums\MitiBroadcastStatus;
use App\Enums\MitiDeliveryStatus;
use App\Jobs\DeliverMitiBroadcast;
use App\Models\MitiBroadcast;
use App\Models\MitiBroadcastDelivery;
use App\Models\TelegramSubscriber;
use App\Models\User;
use App\Services\Telegram\TelegramApiException;
use App\Services\Telegram\TelegramBot;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Admin broadcasts through the unified bot to every active subscriber, with
 * an optional photo, video or document. Delivery is queued and rate limited;
 * people who blocked the bot (or never started it) are deactivated.
 */
final class BroadcastService
{
    private const PHOTO_MAX = 10 * 1024 * 1024;

    private const FILE_MAX = 50 * 1024 * 1024;

    public function __construct(private readonly TelegramBot $bot) {}

    public function create(?string $text, ?UploadedFile $file, User $admin): MitiBroadcast
    {
        $text = $text === null ? null : trim($text);
        $text = $text === '' ? null : $text;
        if ($text === null && $file === null) {
            throw ValidationException::withMessages(['text' => __('miti.broadcastEmpty')]);
        }
        if ($text !== null && mb_strlen($text) > ($file === null ? 4096 : 1024)) {
            throw ValidationException::withMessages(['text' => __('miti.broadcastTooLong', ['max' => $file === null ? 4096 : 1024])]);
        }

        $attributes = ['text' => $text, 'status' => MitiBroadcastStatus::Queued, 'created_by' => $admin->id];
        if ($file !== null) {
            $mime = $file->getMimeType() ?? 'application/octet-stream';
            $size = (int) $file->getSize();
            if ($size > self::FILE_MAX) {
                throw ValidationException::withMessages(['file' => __('miti.broadcastFileTooLarge')]);
            }
            $attributes += [
                'file_disk' => 'local',
                'file_path' => $file->store('miti/broadcasts', 'local'),
                'file_name' => mb_substr(basename($file->getClientOriginalName()), 0, 250),
                'file_mime' => $mime,
                'file_size' => $size,
                'file_kind' => $this->kind($mime, $size),
            ];
        }

        $broadcast = MitiBroadcast::query()->create($attributes);
        DeliverMitiBroadcast::dispatch($broadcast->id)->afterCommit();

        return $broadcast;
    }

    /** Creates one pending delivery per active subscriber, once. */
    public function prepare(MitiBroadcast $broadcast): void
    {
        DB::transaction(function () use ($broadcast): void {
            $locked = MitiBroadcast::query()->lockForUpdate()->findOrFail($broadcast->id);
            if ($locked->status !== MitiBroadcastStatus::Queued) {
                return;
            }
            DB::statement(<<<'SQL'
                INSERT INTO miti_broadcast_deliveries (broadcast_id, subscriber_id, status, attempts, created_at, updated_at)
                SELECT ?, id, 'pending', 0, now(), now() FROM telegram_subscribers WHERE is_active
                ON CONFLICT (broadcast_id, subscriber_id) DO NOTHING
                SQL, [$locked->id]);
            $locked->forceFill([
                'status' => MitiBroadcastStatus::Sending,
                'started_at' => now(),
                'total_recipients' => $locked->deliveries()->count(),
            ])->save();
        });
    }

    /**
     * Sends one delivery. Returns the seconds Telegram asked to wait when it
     * rate-limited the bot, else null.
     */
    public function deliver(MitiBroadcast $broadcast, MitiBroadcastDelivery $delivery, TelegramSubscriber $subscriber): ?int
    {
        $delivery->increment('attempts');
        try {
            $result = $this->send($broadcast, $subscriber->chat_id);
            $delivery->forceFill(['status' => MitiDeliveryStatus::Sent, 'sent_at' => now(), 'last_error' => null,
                'telegram_message_id' => is_array($result) && is_int($result['message_id'] ?? null) ? $result['message_id'] : null])->save();

            return null;
        } catch (TelegramApiException $exception) {
            $error = trim(($exception->errorCode ?? '').' '.($exception->description ?? $exception->getMessage()));
            if ($exception->recipientUnreachable()) {
                $delivery->forceFill(['status' => MitiDeliveryStatus::Blocked, 'last_error' => $error])->save();
                $subscriber->forceFill(['is_active' => false, 'blocked_at' => now()])->save();

                return null;
            }
            $giveUp = ! $exception->isTransient() || $delivery->attempts >= (int) config('miti.broadcasts.max_attempts');
            $delivery->forceFill(['status' => $giveUp ? MitiDeliveryStatus::Failed : MitiDeliveryStatus::Pending, 'last_error' => $error])->save();
            $broadcast->forceFill(['last_error' => $error])->save();

            return $exception->isRateLimited() ? max(1, (int) $exception->retryAfter) : null;
        }
    }

    /** Recounts the deliveries and closes the broadcast when nothing is left to send. */
    public function refresh(MitiBroadcast $broadcast): bool
    {
        $counts = $broadcast->deliveries()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');
        $pending = (int) ($counts[MitiDeliveryStatus::Pending->value] ?? 0);
        $broadcast->forceFill([
            'sent_count' => (int) ($counts[MitiDeliveryStatus::Sent->value] ?? 0),
            'failed_count' => (int) ($counts[MitiDeliveryStatus::Failed->value] ?? 0),
            'blocked_count' => (int) ($counts[MitiDeliveryStatus::Blocked->value] ?? 0),
            ...($pending === 0 ? ['status' => MitiBroadcastStatus::Completed, 'completed_at' => now()] : []),
        ])->save();

        return $pending > 0;
    }

    private function send(MitiBroadcast $broadcast, int $chatId): mixed
    {
        if ($broadcast->file_kind === null) {
            return $this->bot->call('sendMessage', ['chat_id' => $chatId, 'text' => (string) $broadcast->text]);
        }

        [$method, $field] = match ($broadcast->file_kind) {
            'photo' => ['sendPhoto', 'photo'],
            'video' => ['sendVideo', 'video'],
            default => ['sendDocument', 'document'],
        };
        $parameters = ['chat_id' => $chatId, ...($broadcast->text === null ? [] : ['caption' => $broadcast->text])];
        if ($broadcast->telegram_file_id !== null) {
            return $this->bot->call($method, [...$parameters, $field => $broadcast->telegram_file_id]);
        }

        $result = $this->bot->call($method, $parameters, [
            'field' => $field,
            'path' => Storage::disk($broadcast->file_disk)->path($broadcast->file_path),
            'name' => $broadcast->file_name ?? $field,
        ]);
        $media = is_array($result) ? ($result[$field] ?? null) : null;
        $fileId = $field === 'photo' && is_array($media) ? (end($media)['file_id'] ?? null) : ($media['file_id'] ?? null);
        if (is_string($fileId)) {
            $broadcast->forceFill(['telegram_file_id' => $fileId])->save();
        }

        return $result;
    }

    private function kind(string $mime, int $size): string
    {
        return match (true) {
            in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true) && $size <= self::PHOTO_MAX => 'photo',
            $mime === 'video/mp4' => 'video',
            default => 'document',
        };
    }
}
