<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Enums\UserStatus;
use App\Http\Controllers\Controller;
use App\Http\Responses\AuthenticatedResponse;
use App\Models\User;
use App\Services\Auth\ImpersonationService;
use App\Services\Telegram\TelegramAccountLinker;
use App\Services\Telegram\TelegramInitData;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The cabinet opened as a Telegram Mini App. Telegram proves who the person
 * is through signed initData; an account linked to that Telegram user is
 * signed in, otherwise the person signs in with the password once and the
 * Mini App links the two.
 */
final class TelegramMiniAppController extends Controller
{
    public function authenticate(Request $request, TelegramInitData $initData, AuthenticatedResponse $authenticated): JsonResponse
    {
        $data = $request->validate(['init_data' => ['required', 'string', 'max:4096']]);
        $telegram = $initData->verify($data['init_data']);

        $user = User::query()->where('telegram_user_id', $telegram['id'])->first();
        if ($user === null) {
            return response()->json(['status' => 'link_required']);
        }
        if ($user->status !== UserStatus::Active || $user->banned_at !== null) {
            return response()->json(['status' => 'account_unavailable'], 403);
        }

        $request->session()->regenerate();

        return $authenticated->make($request, $user, remember: true);
    }

    public function link(Request $request, TelegramInitData $initData, TelegramAccountLinker $linker, ImpersonationService $impersonation): JsonResponse
    {
        $data = $request->validate(['init_data' => ['required', 'string', 'max:4096']]);
        abort_if($impersonation->isActive($request), 403, __('miti.telegramImpersonation'));
        $telegram = $initData->verify($data['init_data']);
        $user = $linker->link($request->user(), $telegram);

        return response()->json(['linked' => true, 'telegram_username' => $user->telegram_username]);
    }
}
