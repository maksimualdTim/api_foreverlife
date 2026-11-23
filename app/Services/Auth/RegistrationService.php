<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Enums\TelegramVerificationPurpose;
use App\Enums\UserStatus;
use App\Models\LedgerAccount;
use App\Models\Notification;
use App\Models\TelegramSubscriber;
use App\Models\TelegramVerification;
use App\Models\User;
use App\Models\UserAgreement;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class RegistrationService
{
    public function __construct(private readonly PublicIdGenerator $publicIds, private readonly TelegramVerificationService $verifications) {}

    /** @param array{first_name: string, last_name: string, phone: string, password: string, sponsor_id: int, agreement_accepted: bool} $data */
    public function validateDetails(array $data): User
    {
        if (User::withTrashed()->where('phone', $data['phone'])->exists()) {
            throw ValidationException::withMessages(['phone' => __('messages.duplicatePhone')]);
        }
        $sponsor = User::query()->whereKey($data['sponsor_id'])->where('role', 'partner')
            ->where('status', UserStatus::Active)->whereNull('banned_at')->first();
        if ($sponsor === null) {
            throw ValidationException::withMessages(['sponsor_id' => __('messages.sponsorUnavailable')]);
        }

        return $sponsor;
    }

    /** @param array{first_name: string, last_name: string, phone: string, password: string, sponsor_id: int, agreement_accepted: bool} $data */
    public function register(array $data, string $locale, ?string $ipAddress, ?string $userAgent, TelegramVerification $verification): User
    {
        return $this->verifications->consume($verification, function (TelegramVerification $verified) use ($data, $locale, $ipAddress, $userAgent): User {
            if ($verified->purpose !== TelegramVerificationPurpose::Registration || $verified->phone !== $data['phone']) {
                throw ValidationException::withMessages(['code' => __('messages.otpInvalid')]);
            }
            $user = $this->createAccount($data, $locale, $ipAddress, $userAgent, [
                'telegram_user_id' => $verified->telegram_user_id,
                'telegram_username' => $verified->telegram_username,
                'phone_verified_at' => $verified->contact_verified_at,
            ]);
            $verified->update(['user_id' => $user->id]);

            return $user;
        });
    }

    /**
     * Registration of a person who signed in with Telegram Login for the first
     * time: the phone number was verified by Telegram, so no code is needed
     * and the account has no usable password.
     *
     * @param  array{first_name: string, last_name: string, sponsor_id: int, agreement_accepted: bool}  $data
     * @param  array{id: int, phone: string, username: ?string}  $telegram
     */
    public function registerWithTelegram(array $data, array $telegram, string $locale, ?string $ipAddress, ?string $userAgent): User
    {
        return DB::transaction(function () use ($data, $telegram, $locale, $ipAddress, $userAgent): User {
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['telegram:'.$telegram['id']]);
            User::withTrashed()->where('telegram_user_id', $telegram['id'])->update(['telegram_user_id' => null, 'telegram_username' => null]);
            $user = $this->createAccount([...$data, 'phone' => $telegram['phone'], 'password' => Str::random(64)], $locale, $ipAddress, $userAgent, [
                'telegram_user_id' => $telegram['id'],
                'telegram_username' => $telegram['username'],
                'phone_verified_at' => now(),
            ]);
            TelegramSubscriber::query()->where('telegram_user_id', $telegram['id'])->update(['user_id' => $user->id, 'updated_at' => now()]);

            return $user;
        });
    }

    /**
     * Creates the partner with its offer acceptance, ledger accounts and the
     * sponsor's notification. Runs inside the caller's transaction.
     *
     * @param  array{first_name: string, last_name: string, phone: string, password: string, sponsor_id: int, agreement_accepted: bool}  $data
     * @param  array{telegram_user_id: ?int, telegram_username: ?string, phone_verified_at: mixed}  $telegram
     */
    private function createAccount(array $data, string $locale, ?string $ipAddress, ?string $userAgent, array $telegram): User
    {
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [$data['phone']]);
        $sponsor = $this->validateDetails($data);
        $user = User::query()->create([
            'public_id' => $this->publicIds->generate($sponsor->market),
            'market' => $sponsor->market,
            'locale' => $locale,
            'first_name' => $data['first_name'],
            'last_name' => $data['last_name'],
            'phone' => $data['phone'],
            'password' => $data['password'],
            'sponsor_id' => $sponsor->id,
            'role' => 'partner',
            'status' => UserStatus::Active,
            'balance' => '0.00',
            ...$telegram,
            'activated_at' => now(),
        ]);
        UserAgreement::query()->create([
            'user_id' => $user->id,
            'type' => 'public_offer',
            'version' => (string) config('registration.offer.version'),
            'locale' => $locale,
            'document_path' => (string) config('registration.offer.documents.'.$locale, config('registration.offer.documents.ru')),
            'accepted_at' => now(),
            'ip_address' => $ipAddress,
            'user_agent' => $userAgent,
        ]);
        LedgerAccount::query()->create(['user_id' => $user->id, 'code' => null, 'type' => 'user', 'asset_code' => 'BALANCE', 'created_at' => now()]);
        LedgerAccount::query()->create(['user_id' => $user->id, 'type' => 'user', 'asset_code' => 'GIFT_BALANCE', 'created_at' => now()]);
        Notification::create(['user_id' => $sponsor->id, 'type' => 'new_sponsored_partner', 'title' => 'У вас новый партнёр!',
            'message' => trim($user->first_name.' '.$user->last_name).' ожидает размещения в бинарной структуре.',
            'data' => ['partner_id' => $user->id, 'public_id' => $user->public_id, 'url' => '/office/tree'], 'created_at' => now()]);

        return $user;
    }
}
