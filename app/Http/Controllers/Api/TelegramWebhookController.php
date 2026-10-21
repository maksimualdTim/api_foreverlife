<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Auth\TelegramVerificationService;
use App\Services\Telegram\TelegramBot;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class TelegramWebhookController extends Controller
{
    public function __invoke(Request $request, TelegramVerificationService $verifications, TelegramBot $bot): JsonResponse
    {
        $secret = (string) config('services.telegram.webhook_secret');
        abort_unless($secret !== '' && hash_equals($secret, (string) $request->header('X-Telegram-Bot-Api-Secret-Token')), 403);
        $message = $request->input('message');
        if (! is_array($message) || ($message['chat']['type'] ?? null) !== 'private'
            || ! is_int($message['from']['id'] ?? null) || ! is_int($message['chat']['id'] ?? null)
            || $message['from']['id'] <= 0 || $message['from']['id'] !== $message['chat']['id'] || ($message['from']['is_bot'] ?? false)) {
            return response()->json(['ok' => true]);
        }
        $senderId = $message['from']['id'];
        $language = $message['from']['language_code'] ?? 'ru';
        $locale = in_array($language, ['ru', 'kk', 'uz'], true) ? $language : 'ru';
        $verification = null;
        try {
            $text = $message['text'] ?? '';
            if (is_string($text) && preg_match('/^\/start(?:@\w+)?\s+([A-Za-z0-9_-]{43})$/', $text, $matches)) {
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
            } else {
                $bot->sendMessage($senderId, __('messages.telegramStartFromWebsite', [], $locale));
            }
        } catch (ValidationException $exception) {
            $bot->sendMessage($senderId, (string) collect($exception->errors())->flatten()->first());
        }

        return response()->json(['ok' => true]);
    }
}
