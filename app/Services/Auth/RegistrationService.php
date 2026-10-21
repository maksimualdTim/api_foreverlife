<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Enums\TelegramVerificationPurpose;
use App\Enums\UserStatus;
use App\Models\LedgerAccount;
use App\Models\Notification;
use App\Models\TelegramVerification;
use App\Models\User;
use App\Models\UserAgreement;
use Illuminate\Support\Facades\DB;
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
                'telegram_user_id' => $verified->telegram_user_id,
                'telegram_username' => $verified->telegram_username,
                'phone_verified_at' => $verified->contact_verified_at,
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
            $verified->update(['user_id' => $user->id]);

            return $user;
        });
    }
}
