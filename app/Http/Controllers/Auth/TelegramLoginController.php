<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Enums\LoginResult;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\TelegramRegisterRequest;
use App\Http\Responses\AuthenticatedResponse;
use App\Services\Auth\RegistrationService;
use App\Services\Auth\TelegramLoginService;
use App\Services\Telegram\TelegramOidc;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The only way to sign in to the website: Telegram Login (OpenID Connect).
 * The browser is sent to Telegram, comes back with an authorization code,
 * and the account with the phone number Telegram verified is signed in. A
 * phone number without an account goes through a short registration first.
 * The authorization request and the pending registration live in the
 * workflow session.
 */
final class TelegramLoginController extends Controller
{
    private const REQUEST_KEY = 'auth.telegram_login';

    private const REGISTRATION_KEY = 'auth.telegram_registration';

    private const REQUEST_TTL_MINUTES = 10;

    private const REGISTRATION_TTL_MINUTES = 30;

    private const BRANCH_TTL_MINUTES = 5;

    public function __construct(private readonly TelegramOidc $oidc) {}

    /** Starts a sign-in: the URL of Telegram's authorization page. */
    public function start(Request $request): JsonResponse
    {
        abort_unless($this->oidc->configured(), 503, __('messages.telegramLoginUnavailable'));

        $authorization = $this->oidc->newRequest();
        $request->session()->forget([self::REGISTRATION_KEY, LoginController::PENDING_BRANCH_KEY]);
        $request->session()->put(self::REQUEST_KEY, [...$authorization, 'expires_at' => now()->addMinutes(self::REQUEST_TTL_MINUTES)->timestamp]);

        return response()->json(['url' => $this->oidc->authorizationUrl($authorization)]);
    }

    /** Telegram sent the browser back: sign in, choose a market, or register. */
    public function callback(Request $request, TelegramLoginService $login, AuthenticatedResponse $authenticated): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:2048'],
            'state' => ['required', 'string', 'max:256'],
        ]);
        $authorization = $request->session()->pull(self::REQUEST_KEY);
        if (! is_array($authorization) || ! isset($authorization['state'], $authorization['verifier'], $authorization['nonce'], $authorization['expires_at'])
            || (int) $authorization['expires_at'] < now()->timestamp || ! hash_equals((string) $authorization['state'], $data['state'])) {
            throw ValidationException::withMessages(['telegram' => __('messages.telegramLoginExpired')]);
        }

        $telegram = $this->oidc->exchange($data['code'], $authorization);
        $attempt = $login->login($telegram['phone']);
        $request->session()->regenerate();

        if ($attempt->result === LoginResult::InvalidCredentials) {
            $request->session()->put(self::REGISTRATION_KEY, [
                'telegram' => $telegram,
                'expires_at' => now()->addMinutes(self::REGISTRATION_TTL_MINUTES)->timestamp,
            ]);

            return response()->json(['status' => 'registration_required', ...$this->registrationState($telegram)]);
        }

        if ($attempt->result === LoginResult::BranchSelectionRequired) {
            $accounts = [];
            foreach ($attempt->branchUsers as $user) {
                $accounts[$user->market] = $user->id;
            }
            $request->session()->put(LoginController::PENDING_BRANCH_KEY, [
                'accounts' => $accounts,
                'remember' => true,
                'telegram' => ['id' => $telegram['id'], 'username' => $telegram['username']],
                'expires_at' => now()->addMinutes(self::BRANCH_TTL_MINUTES)->timestamp,
            ]);

            return response()->json(['status' => 'branch_selection_required']);
        }

        if ($attempt->result !== LoginResult::Success || $attempt->user === null) {
            throw ValidationException::withMessages(['auth' => $attempt->result->value]);
        }

        $user = $login->attach($attempt->user, $telegram);

        return $authenticated->make($request, $user, remember: true);
    }

    /** The registration waiting after a first Telegram sign-in. */
    public function registration(Request $request): JsonResponse
    {
        $telegram = $this->pendingRegistration($request);
        abort_if($telegram === null, 404);

        return response()->json($this->registrationState($telegram));
    }

    public function register(TelegramRegisterRequest $request, RegistrationService $registration, AuthenticatedResponse $authenticated): JsonResponse
    {
        $telegram = $this->pendingRegistration($request);
        if ($telegram === null) {
            throw ValidationException::withMessages(['telegram' => __('messages.telegramLoginExpired')]);
        }

        $user = $registration->registerWithTelegram(
            $request->validated(), $telegram, app()->getLocale(), $request->ip(), $request->userAgent(),
        );
        $request->session()->forget(self::REGISTRATION_KEY);
        $request->session()->regenerate();

        return $authenticated->make($request, $user, remember: true, status: 201);
    }

    /** @return array{id: int, phone: string, username: ?string, first_name: ?string, last_name: ?string}|null */
    private function pendingRegistration(Request $request): ?array
    {
        $pending = $request->session()->get(self::REGISTRATION_KEY);
        if (! is_array($pending) || ! is_array($pending['telegram'] ?? null) || (int) ($pending['expires_at'] ?? 0) < now()->timestamp) {
            $request->session()->forget(self::REGISTRATION_KEY);

            return null;
        }

        return $pending['telegram'];
    }

    /**
     * @param  array{phone: string, username: ?string, first_name: ?string, last_name: ?string}  $telegram
     * @return array<string, mixed>
     */
    private function registrationState(array $telegram): array
    {
        $locale = app()->getLocale();

        return [
            'phone' => $telegram['phone'],
            'telegramUsername' => $telegram['username'],
            'draft' => ['first_name' => $telegram['first_name'] ?? '', 'last_name' => $telegram['last_name'] ?? ''],
            'offer' => ['version' => (string) config('registration.offer.version'), 'locale' => $locale,
                'url' => (string) config('registration.offer.documents.'.$locale, config('registration.offer.documents.ru'))],
        ];
    }
}
