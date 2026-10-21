<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\BonusSettlement;
use App\Models\PaymentSetting;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class OfficeMaintenanceService
{
    public const DEFAULT_MESSAGE = 'Сайт временно на обслуживании. Идёт начисление бонусов. Пожалуйста, попробуйте позже.';

    private const SETTINGS_ID = 1;

    public function isEnabled(): bool
    {
        return $this->settings()->office_maintenance_enabled;
    }

    public function message(): string
    {
        $message = (string) ($this->settings()->office_maintenance_message ?? '');

        return trim($message) === '' ? self::DEFAULT_MESSAGE : $message;
    }

    /**
     * @return array{enabled: bool, message: string}
     */
    public function configuration(): array
    {
        $settings = $this->settings();
        $message = (string) ($settings->office_maintenance_message ?? '');

        return [
            'enabled' => $settings->office_maintenance_enabled,
            'message' => trim($message) === '' ? self::DEFAULT_MESSAGE : $message,
        ];
    }

    public function enable(?int $updatedByUserId = null): void
    {
        $this->persist([
            'office_maintenance_enabled' => true,
        ], $updatedByUserId);
    }

    public function disable(?int $updatedByUserId = null): void
    {
        $this->persist([
            'office_maintenance_enabled' => false,
        ], $updatedByUserId);
    }

    public function updateConfiguration(
        bool $enabled,
        ?string $message,
        ?int $updatedByUserId = null,
    ): void {
        $this->persist([
            'office_maintenance_enabled' => $enabled,
            'office_maintenance_message' => $message ?? '',
        ], $updatedByUserId);
    }

    /** @param array<string, mixed> $attributes */
    private function persist(array $attributes, ?int $updatedByUserId): void
    {
        if ($updatedByUserId !== null) {
            $attributes['updated_by_user_id'] = $updatedByUserId;
        }

        DB::transaction(function () use ($attributes): void {
            $settings = PaymentSetting::whereKey(self::SETTINGS_ID)->lockForUpdate()->firstOrFail();
            if (($attributes['office_maintenance_enabled'] ?? null) === false && BonusSettlement::whereNull('completed_at')->exists()) {
                throw ValidationException::withMessages(['enabled' => __('commerce.settlementIncomplete')]);
            }
            $settings->forceFill($attributes)->save();
        });
    }

    private function settings(): PaymentSetting
    {
        return PaymentSetting::query()->findOrFail(self::SETTINGS_ID);
    }
}
