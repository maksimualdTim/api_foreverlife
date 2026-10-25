<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Auth\TelegramVerificationService;
use App\Services\Telegram\TelegramBot;
use App\Services\Telegram\TelegramSubscribers;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * The single Forever Life bot: registration and recovery verification
 * (/start <token> + own contact), the cabinet as a Mini App (/start, /cabinet)
 * and the subscriber list MITI broadcasts go to.
 */
final class TelegramWebhookController extends Controller
{
    public function __invoke(Request $request, TelegramVerificationService $verifications, TelegramBot $bot, TelegramSubscribers $subscribers): JsonResponse
    {
        $secret = (string) config('services.telegram.webhook_secret');
        abort_unless($secret !== '' && hash_equals($secret, (string) $request->header('X-Telegram-Bot-Api-Secret-Token')), 403);

        $membership = $request->input('my_chat_member');
        if (is_array($membership) && ($membership['chat']['type'] ?? null) === 'private' && is_int($membership['from']['id'] ?? null)) {
            if (in_array($membership['new_chat_member']['status'] ?? null, ['kicked', 'left'], true)) {
                $subscribers->blocked($membership['from']['id']);
            }

            return response()->json(['ok' => true]);
        }

        $message = $request->input('message');
        if (! is_array($message) || ($message['chat']['type'] ?? null) !== 'private'
            || ! is_int($message['from']['id'] ?? null) || ! is_int($message['chat']['id'] ?? null)
            || $message['from']['id'] <= 0 || $message['from']['id'] !== $message['chat']['id'] || ($message['from']['is_bot'] ?? false)) {
            return response()->json(['ok' => true]);
        }
        $senderId = $message['from']['id'];
        $language = $message['from']['language_code'] ?? 'ru';
        $locale = in_array($language, ['ru', 'kk', 'uz'], true) ? $language : 'ru';
        $text = is_string($message['text'] ?? null) ? trim($message['text']) : '';
        $verification = null;

        if (preg_match('/^\/start(?:@\w+)?(?:\s|$)/', $text)) {
            $from = $message['from'];
            $subscribers->started([
                'id' => $senderId,
                'username' => is_string($from['username'] ?? null) ? $from['username'] : null,
                'first_name' => is_string($from['first_name'] ?? null) ? $from['first_name'] : null,
                'last_name' => is_string($from['last_name'] ?? null) ? $from['last_name'] : null,
                'language_code' => is_string($from['language_code'] ?? null) ? mb_substr($from['language_code'], 0, 16) : null,
            ]);
        }

        try {
            if (preg_match('/^\/start(?:@\w+)?\s+([A-Za-z0-9_-]{43})$/', $text, $matches)) {
                $verification = $verifications->bind($matches[1], $senderId);
                $locale = $verification->locale;
                if ($verification->contact_verified_at !== null) {
                    $bot->sendMessage($senderId, __('messages.telegramReturnToWebsite', [], $locale));
                } else {
                    $bot->sendMessage($senderId, __('messages.telegramShareContact', ['phone' => $verification->phone], $locale), [
                        'reply_markup' => ['keyboard' => [[['text' => __('messages.telegramContactButton', [], $locale), 'request_contact' => true]]],
                            'resize_keyboard' => true, 'one_time_keyboard' => true],
                    ]);
                }
            } elseif (isset($message['contact'])) {
                $contact = $message['contact'];
                if (! is_array($contact) || ($contact['user_id'] ?? null) !== $senderId || ! is_string($contact['phone_number'] ?? null)) {
                    throw ValidationException::withMessages(['code' => __('messages.telegramOwnContact', [], $locale)]);
                }
                $verification = $verifications->confirmContact($senderId, $contact['phone_number'],
                    is_string($message['from']['username'] ?? null) ? $message['from']['username'] : null);
            } elseif (preg_match('/^\/(?:start|cabinet|app|miti)(?:@\w+)?(?:\s.*)?$/s', $text)) {
                $this->sendCabinet($bot, $senderId, $locale);
            } else {
                $bot->sendMessage($senderId, __('messages.telegramStartFromWebsite', [], $locale));
            }
        } catch (ValidationException $exception) {
            $bot->sendMessage($senderId, (string) collect($exception->errors())->flatten()->first());
        }

        return response()->json(['ok' => true]);
    }

    /** Welcome with a button that opens the personal cabinet inside Telegram. */
    private function sendCabinet(TelegramBot $bot, int $chatId, string $locale): void
    {
        $keyboard = $bot->cabinetKeyboard(__('miti.botOpenCabinet', [], $locale));
        try {
            $bot->sendMessage($chatId, __('miti.botWelcome', [], $locale), $keyboard === null ? [] : ['reply_markup' => $keyboard]);
        } catch (RuntimeException) {
            // The person may have blocked the bot meanwhile; nothing else to do.
        }
    }
}
