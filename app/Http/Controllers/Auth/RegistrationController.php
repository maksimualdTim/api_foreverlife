<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Enums\TelegramVerificationPurpose;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\RegisterRequest;
use App\Http\Responses\AuthenticatedResponse;
use App\Models\TelegramVerification;
use App\Models\User;
use App\Services\Auth\IssuedTelegramVerification;
use App\Services\Auth\RegistrationService;
use App\Services\Auth\TelegramVerificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Registration with Telegram phone verification. The pending verification
 * and the submitted details live in the workflow session until the code is
 * confirmed; every operation answers with the resulting registration state.
 */
final class RegistrationController extends Controller
{
    private const SESSION_KEY = 'registration.pending';

    private const DRAFT_KEY = 'registration.draft';

    public function __construct(private readonly TelegramVerificationService $verifications) {}

    /** Current registration state: pending verification, saved draft, sponsor and the public offer. */
    public function show(Request $request): JsonResponse
    {
        return response()->json($this->state($request));
    }

    public function store(RegisterRequest $request, RegistrationService $registration): JsonResponse
    {
        $data = $request->validated();
        $registration->validateDetails($data);
        $data['password'] = Hash::make($data['password']);
        unset($data['password_confirmation']);
        try {
            $issued = DB::transaction(function () use ($request, $data): IssuedTelegramVerification {
                $this->verifications->revoke($this->pending($request));

                return $this->verifications->issue(TelegramVerificationPurpose::Registration, $data['phone'], app()->getLocale());
            });
        } catch (RuntimeException) {
            throw ValidationException::withMessages(['phone' => __('messages.telegramUnavailable')]);
        }
        $request->session()->regenerate();
        $request->session()->put(self::SESSION_KEY, $issued->sessionState());
        $request->session()->put(self::DRAFT_KEY, ['data' => $data, 'locale' => app()->getLocale(), 'ip' => $request->ip(), 'agent' => $request->userAgent()]);

        return response()->json($this->state($request));
    }

    public function verify(Request $request, RegistrationService $registration, AuthenticatedResponse $authenticated): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'regex:/^\d{6}$/']]);
        $verification = $this->pending($request);
        $draft = $request->session()->get(self::DRAFT_KEY);
        abort_unless($verification !== null && is_array($draft), 404);
        $this->verifications->verify($verification, $data['code']);
        $user = $registration->register($draft['data'], $draft['locale'], $draft['ip'], $draft['agent'], $verification);
        $request->session()->forget([self::SESSION_KEY, self::DRAFT_KEY]);
        $request->session()->regenerate();

        return $authenticated->make($request, $user, status: 201);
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

    /** Back to the form: the pending verification is revoked, the draft is kept. */
    public function edit(Request $request): JsonResponse
    {
        $this->verifications->revoke($this->pending($request));
        $request->session()->forget(self::SESSION_KEY);

        return response()->json($this->state($request));
    }

    /** @return array<string, mixed> */
    private function state(Request $request): array
    {
        $pending = $request->session()->get(self::SESSION_KEY);
        $verification = $this->verifications->fromSession($pending, TelegramVerificationPurpose::Registration);
        $draft = $request->session()->get(self::DRAFT_KEY, []);
        $sponsor = isset($draft['data']['sponsor_id']) ? User::query()->find($draft['data']['sponsor_id']) : null;

        return [
            'verification' => $verification ? $this->verifications->state($verification, $pending['token']) : null,
            'draft' => Arr::only($draft['data'] ?? [], ['first_name', 'last_name', 'phone', 'sponsor_id', 'agreement_accepted']),
            'sponsor' => $sponsor ? ['id' => $sponsor->id, 'publicId' => $sponsor->public_id, 'firstName' => $sponsor->first_name,
                'lastName' => $sponsor->last_name, 'phone' => $sponsor->phone, 'market' => $sponsor->market] : null,
            'offer' => ['version' => (string) config('registration.offer.version'), 'locale' => app()->getLocale(),
                'url' => (string) config('registration.offer.documents.'.app()->getLocale(), config('registration.offer.documents.ru'))],
        ];
    }

    private function pending(Request $request): ?TelegramVerification
    {
        return $this->verifications->fromSession($request->session()->get(self::SESSION_KEY), TelegramVerificationPurpose::Registration);
    }
}
