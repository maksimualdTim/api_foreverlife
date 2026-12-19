<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminTopUp;
use App\Services\Telegram\TelegramApiException;
use App\Services\Telegram\TelegramBot;
use App\Services\Wallet\AdminTopUpService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/** The administrator's own balance: free top-up confirmed with a Telegram code. */
final class BalanceController extends Controller
{
    public function store(Request $request, AdminTopUpService $service, TelegramBot $bot): JsonResponse
    {
        $data = $request->validate(['amount' => ['bail', 'required', 'string', 'regex:/^(?:0|[1-9]\d{0,8})(?:\.\d{1,2})?$/', 'not_regex:/^0(?:\.0{1,2})?$/']],
            ['amount.regex' => __('messages.invalidAmount'), 'amount.not_regex' => __('messages.positiveAmount')]);
        try {
            $topUp = $service->request($request->user(), $data['amount']);
        } catch (RuntimeException $exception) {
            if ($exception instanceof TelegramApiException && $exception->recipientUnreachable()) {
                return response()->json(['message' => __('messages.adminTopUpStartBot'), 'code' => 'telegram_bot_required', 'bot_url' => $bot->startLink()], 409);
            }

            return response()->json(['message' => __('messages.telegramUnavailable'), 'code' => 'telegram_unavailable'], 503);
        }

        return response()->json(['id' => $topUp->public_id, 'amount' => $topUp->amount, 'expires_at' => $topUp->expires_at->toISOString()], 201);
    }

    public function confirm(Request $request, AdminTopUp $topUp, AdminTopUpService $service): JsonResponse
    {
        abort_unless($topUp->user_id === $request->user()->id, 404);
        $data = $request->validate(['code' => ['required', 'string', 'regex:/^\d{6}$/']], ['code.regex' => __('messages.otpInvalid')]);

        return response()->json(['status' => 'credited', 'balance' => $service->confirm($request->user(), $topUp, $data['code'])]);
    }
}
