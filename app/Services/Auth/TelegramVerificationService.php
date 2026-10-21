<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Enums\TelegramVerificationPurpose;
use App\Enums\UserStatus;
use App\Models\TelegramVerification;
use App\Models\User;
use App\Services\Telegram\TelegramBot;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

final class TelegramVerificationService
{
    public function __construct(private readonly PhoneNormalizer $phones, private readonly TelegramBot $bot) {}

    public function issue(TelegramVerificationPurpose $purpose, string $phone, string $locale, ?User $user = null): IssuedTelegramVerification
    {
        return DB::transaction(function () use ($purpose, $phone, $locale, $user): IssuedTelegramVerification {
            if ($user !== null) {
                $user = User::query()->lockForUpdate()->findOrFail($user->id);
            }
            $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
            $this->bot->link($token);

            if ($user !== null) {
                DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['verification:'.$purpose->value.':'.$user->id]);
                if (TelegramVerification::query()->where('user_id', $user->id)->where('purpose', $purpose)
                    ->whereNull('revoked_at')->whereNull('consumed_at')->where(function (Builder $query): void {
                        $query->where('otp_expires_at', '>', now())->orWhere('verified_at', '>', now()->subMinutes(15));
                    })->exists()) {
                    $this->fail('otpWait');
                }
                TelegramVerification::query()->where('user_id', $user->id)->where('purpose', $purpose)
                    ->whereNull('revoked_at')->whereNull('consumed_at')->update(['revoked_at' => now()]);
            }

            $linked = $purpose === TelegramVerificationPurpose::PasswordReset && $user?->telegram_user_id !== null;
            $verification = TelegramVerification::query()->create([
                'user_id' => $user?->id,
                'purpose' => $purpose,
                'phone' => $phone,
                'locale' => $locale,
                'token_hash' => hash('sha256', $token),
                'telegram_user_id' => $linked ? $user->telegram_user_id : null,
                'telegram_username' => $linked ? $user->telegram_username : null,
                'contact_verified_at' => $linked ? now() : null,
                'expires_at' => now()->addMinutes((int) config('registration.verification_ttl_minutes')),
            ]);

            if ($linked) {
                $this->sendOtp($verification);
            }

            return new IssuedTelegramVerification($verification, $token);
        });
    }

    public function fromSession(mixed $state, TelegramVerificationPurpose $purpose): ?TelegramVerification
    {
        if (! is_array($state) || ! isset($state['id'], $state['token']) || ! is_string($state['token'])) {
            return null;
        }

        return TelegramVerification::query()->whereKey($state['id'])->where('purpose', $purpose)
            ->where('token_hash', hash('sha256', $state['token']))->whereNull('revoked_at')->whereNull('consumed_at')->first();
    }

    /** @return array{id: int, phone: string, telegramUrl: string, contactConfirmed: bool, otpExpiresAt: ?string, expiresAt: string, verified: bool, locked: bool} */
    public function state(TelegramVerification $verification, string $token): array
    {
        return [
            'id' => $verification->id,
            'phone' => $verification->phone,
            'telegramUrl' => $this->bot->link($token),
            'contactConfirmed' => $verification->contact_verified_at !== null,
            'otpExpiresAt' => $verification->otp_expires_at?->toISOString(),
            'expiresAt' => $verification->expires_at->toISOString(),
            'verified' => $verification->expires_at->isFuture() && $verification->verified_at !== null && $verification->verified_at->addMinutes((int) config('registration.otp_ttl_minutes'))->isFuture(),
            'locked' => $verification->attempts >= (int) config('registration.otp_max_attempts'),
        ];
    }

    public function bind(string $token, int $telegramUserId): TelegramVerification
    {
        return DB::transaction(function () use ($token, $telegramUserId): TelegramVerification {
            $verification = TelegramVerification::query()->whereIn('purpose', TelegramVerificationPurpose::cases())
                ->where('token_hash', hash('sha256', $token))->first();
            if ($verification === null || $telegramUserId <= 0) {
                $this->fail('verificationExpired');
            }
            $verification = $this->lockVerification($verification);
            app()->setLocale($verification->locale);
            $this->assertAvailable($verification);
            if ($verification->telegram_user_id !== null && $verification->telegram_user_id !== $telegramUserId) {
                $this->fail('telegramAlreadyLinked');
            }
            $verification->update(['telegram_user_id' => $telegramUserId, 'bound_at' => now()]);

            return $verification;
        });
    }

    public function confirmContact(int $telegramUserId, string $phone, ?string $username): TelegramVerification
    {
        return DB::transaction(function () use ($telegramUserId, $phone, $username): TelegramVerification {
            $verification = TelegramVerification::query()->whereIn('purpose', TelegramVerificationPurpose::cases())
                ->where('telegram_user_id', $telegramUserId)
                ->whereNull('revoked_at')->whereNull('consumed_at')->where('expires_at', '>', now())
                ->whereNotNull('bound_at')->latest('bound_at')->latest('id')->first();
            if ($verification === null) {
                $this->fail('verificationExpired');
            }
            $verification = $this->lockVerification($verification);
            app()->setLocale($verification->locale);
            $this->assertAvailable($verification);
            try {
                $normalizedPhone = $this->phones->normalize($phone);
            } catch (\InvalidArgumentException) {
                $this->fail('telegramPhoneMismatch');
            }
            if ($normalizedPhone !== $verification->phone) {
                $this->fail('telegramPhoneMismatch');
            }
            $this->assertTelegramAvailable($verification);
            if ($verification->contact_verified_at !== null) {
                return $verification;
            }
            $verification->update(['contact_verified_at' => now(), 'telegram_username' => $username]);

            $this->sendOtp($verification);

            return $verification;
        });
    }

    public function resend(TelegramVerification $verification): void
    {
        DB::transaction(function () use ($verification): void {
            $locked = $this->lockVerification($verification);
            $this->assertAvailable($locked);
            if ($locked->verified_at !== null && $locked->verified_at->addMinutes((int) config('registration.otp_ttl_minutes'))->isFuture()) {
                $this->fail('otpWait');
            }
            $this->sendOtp($locked);
        });
    }

    public function verify(TelegramVerification $verification, string $code): void
    {
        $error = DB::transaction(function () use ($verification, $code): ?string {
            $locked = $this->lockVerification($verification);
            $this->assertAvailable($locked);
            if ($locked->otp_hash === null || $locked->otp_expires_at === null || ! $locked->otp_expires_at->isFuture()
                || $locked->verified_at !== null) {
                return 'otpExpired';
            }
            if ($locked->attempts >= (int) config('registration.otp_max_attempts')) {
                return 'otpAttempts';
            }
            if (! Hash::check($code, $locked->otp_hash)) {
                $locked->increment('attempts');

                return $locked->attempts >= (int) config('registration.otp_max_attempts') ? 'otpAttempts' : 'otpInvalid';
            }
            $locked->update(['verified_at' => now(), 'otp_hash' => null]);

            return null;
        });
        if ($error !== null) {
            $this->fail($error);
        }
    }

    /** @param Closure(TelegramVerification): mixed $action */
    public function consume(TelegramVerification $verification, Closure $action): mixed
    {
        return DB::transaction(function () use ($verification, $action): mixed {
            $locked = $this->lockVerification($verification);
            $this->assertAvailable($locked);
            if ($locked->verified_at === null || ! $locked->verified_at->addMinutes((int) config('registration.otp_ttl_minutes'))->isFuture()) {
                $this->fail('otpExpired');
            }
            $this->assertTelegramAvailable($locked);
            $result = $action($locked);
            $locked->update(['consumed_at' => now()]);

            return $result;
        });
    }

    public function revoke(?TelegramVerification $verification): void
    {
        if ($verification !== null) {
            $verification->update(['revoked_at' => now(), 'otp_hash' => null]);
        }
    }

    public function eligibleUser(TelegramVerification $verification): User
    {
        $user = User::query()->lockForUpdate()->find($verification->user_id);
        if ($user === null || $user->status !== UserStatus::Active || $user->banned_at !== null || $user->phone !== $verification->phone
            || ($user->telegram_user_id !== null && $user->telegram_user_id !== $verification->telegram_user_id)) {
            $this->fail('accountRecoveryUnavailable');
        }

        return $user;
    }

    private function sendOtp(TelegramVerification $verification): void
    {
        if ($verification->contact_verified_at === null || $verification->telegram_user_id === null) {
            $this->fail('telegramContactRequired');
        }
        if ($verification->otp_expires_at?->isFuture()) {
            $this->fail('otpWait');
        }
        if ($verification->user_id !== null) {
            $this->eligibleUser($verification);
        }
        do {
            $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        } while ($verification->otp_hash !== null && Hash::check($code, $verification->otp_hash));
        $verification->update(['otp_hash' => Hash::make($code), 'otp_expires_at' => now()->addMinutes((int) config('registration.otp_ttl_minutes')),
            'attempts' => 0, 'verified_at' => null]);
        $this->bot->sendMessage($verification->telegram_user_id,
            __('messages.telegramOtp', ['code' => $code, 'purpose' => __('messages.otpPurpose_'.$verification->purpose->value, [], $verification->locale)], $verification->locale),
            ['parse_mode' => 'Markdown', 'reply_markup' => ['remove_keyboard' => true]]);
    }

    private function lockVerification(TelegramVerification $verification): TelegramVerification
    {
        /** User locks precede verification locks because password reset revokes sibling verifications. */
        if ($verification->user_id !== null) {
            User::withTrashed()->lockForUpdate()->find($verification->user_id);
        }

        return TelegramVerification::query()->lockForUpdate()->findOrFail($verification->id);
    }

    private function assertAvailable(TelegramVerification $verification): void
    {
        if ($verification->revoked_at !== null || $verification->consumed_at !== null || ! $verification->expires_at->isFuture()) {
            $this->fail('verificationExpired');
        }
    }

    private function assertTelegramAvailable(TelegramVerification $verification): void
    {
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['telegram:'.$verification->telegram_user_id]);
        $query = User::withTrashed()->where('telegram_user_id', $verification->telegram_user_id);
        if ($verification->user_id !== null) {
            $query->whereKeyNot($verification->user_id);
        }
        if ($query->exists()) {
            $this->fail('telegramAlreadyLinked');
        }
    }

    private function fail(string $key): never
    {
        throw ValidationException::withMessages(['code' => __('messages.'.$key)]);
    }
}
