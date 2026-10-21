<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Enums\TelegramVerificationPurpose;
use App\Enums\UserStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\PasswordRecoveryRequest;
use App\Models\TelegramVerification;
use App\Models\User;
use App\Services\Auth\TelegramVerificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Password recovery through Telegram. Branch choice and the pending
 * verification live in the workflow session; every step answers with the
 * resulting recovery state. Success is a plain operation result: the client
 * shows its own confirmation.
 */
final class PasswordResetController extends Controller
{
    private const SESSION_KEY = 'password.recovery';

    private const BRANCH_SESSION_KEY = 'password.recovery_branch';

    public function __construct(private readonly TelegramVerificationService $verifications) {}

    public function show(Request $request): JsonResponse
    {
        return response()->json($this->state($request));
    }

    public function store(PasswordRecoveryRequest $request): JsonResponse
    {
        $users = User::query()->where('phone', $request->validated('phone'))->orderByDesc('market')->get();
        if ($users->isEmpty()) {
            throw ValidationException::withMessages(['phone' => __('messages.accountRecoveryUnavailable')]);
        }

        if ($users->count() > 1) {
            $this->verifications->revoke($this->pending($request));
            $request->session()->forget(self::SESSION_KEY);
            $request->session()->regenerate();
            $request->session()->put(self::BRANCH_SESSION_KEY, [
                'phone' => $request->validated('phone'),
                'accounts' => $users->pluck('id', 'market')->all(),
                'expires_at' => now()->addMinutes(5)->timestamp,
            ]);

            return response()->json($this->state($request));
        }

        return $this->beginRecovery($request, $users->first());
    }

    public function selectBranch(Request $request): JsonResponse
    {
        $data = $request->validate(['market' => ['required', 'string', 'in:UZ,KZ']]);
        $pending = $this->pendingBranch($request);
        if ($pending === null) {
            throw ValidationException::withMessages(['phone' => __('messages.verificationExpired')]);
        }
        $user = User::query()->whereKey($pending['accounts'][$data['market']] ?? null)->where('phone', $pending['phone'])->where('market', $data['market'])->first();
        if ($user === null) {
            throw ValidationException::withMessages(['market' => __('messages.accountRecoveryUnavailable')]);
        }

        return $this->beginRecovery($request, $user);
    }

    public function verify(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'regex:/^\d{6}$/']]);
        $verification = $this->pending($request);
        abort_if($verification === null, 404);
        $this->verifications->verify($verification, $data['code']);
        $request->session()->regenerate();

        return response()->json($this->state($request));
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate(['password' => ['required', 'string', 'confirmed', Password::min(8), 'max:128']]);
        $verification = $this->pending($request);
        abort_if($verification === null, 404);
        $this->verifications->consume($verification, function (TelegramVerification $verified) use ($data): void {
            $user = $this->verifications->eligibleUser($verified);
            // The new password changes the token fingerprint, which signs every client out.
            $user->forceFill(['password' => $data['password'], 'remember_token' => Str::random(60),
                'telegram_user_id' => $verified->telegram_user_id, 'telegram_username' => $verified->telegram_username,
                'phone_verified_at' => $verified->contact_verified_at])->save();
            TelegramVerification::query()->where('user_id', $user->id)->whereKeyNot($verified->id)
                ->whereNull('consumed_at')->update(['revoked_at' => now(), 'otp_hash' => null]);
        });
        $request->session()->forget([self::SESSION_KEY, self::BRANCH_SESSION_KEY]);
        $request->session()->regenerate();

        return response()->json(['status' => 'password_reset']);
    }

    public function resend(Request $request): JsonResponse
    {
        $verification = $this->pending($request);
        abort_if($verification === null, 404);
        try {
            $this->verifications->resend($verification);
        } catch (RuntimeException) {
            throw ValidationException::withMessages(['code' => __('messages.telegramUnavailable')]);
        }

        return response()->json($this->state($request));
    }

    public function destroy(Request $request): JsonResponse
    {
        $this->verifications->revoke($this->pending($request));
        $request->session()->forget([self::SESSION_KEY, self::BRANCH_SESSION_KEY]);

        return response()->json($this->state($request));
    }

    private function beginRecovery(Request $request, User $user): JsonResponse
    {
        if ($user->status !== UserStatus::Active || $user->banned_at !== null) {
            throw ValidationException::withMessages(['phone' => __('messages.accountRecoveryUnavailable')]);
        }
        try {
            $issued = $this->verifications->issue(TelegramVerificationPurpose::PasswordReset, $user->phone, app()->getLocale(), $user);
        } catch (RuntimeException) {
            throw ValidationException::withMessages(['phone' => __('messages.telegramUnavailable')]);
        }
        $request->session()->regenerate();
        $request->session()->put(self::SESSION_KEY, $issued->sessionState());
        $request->session()->forget(self::BRANCH_SESSION_KEY);

        return response()->json($this->state($request));
    }

    /** @return array{verification: array<string, mixed>|null, branchSelection: array{phone: string, markets: list<string>}|null} */
    private function state(Request $request): array
    {
        $pending = $request->session()->get(self::SESSION_KEY);
        $verification = $this->verifications->fromSession($pending, TelegramVerificationPurpose::PasswordReset);
        $branch = $this->pendingBranch($request);

        return [
            'verification' => $verification ? $this->verifications->state($verification, $pending['token']) : null,
            'branchSelection' => $branch ? ['phone' => $branch['phone'], 'markets' => array_keys($branch['accounts'])] : null,
        ];
    }

    private function pending(Request $request): ?TelegramVerification
    {
        return $this->verifications->fromSession($request->session()->get(self::SESSION_KEY), TelegramVerificationPurpose::PasswordReset);
    }

    /** @return array{phone: string, accounts: array<string, int>, expires_at: int}|null */
    private function pendingBranch(Request $request): ?array
    {
        $pending = $request->session()->get(self::BRANCH_SESSION_KEY);
        if (! is_array($pending) || ! isset($pending['phone'], $pending['accounts'], $pending['expires_at'])
            || ! is_array($pending['accounts']) || $pending['expires_at'] <= now()->timestamp) {
            $request->session()->forget(self::BRANCH_SESSION_KEY);

            return null;
        }

        return $pending;
    }
}
