<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UpdatePaymentSettingsRequest;
use App\Models\PaymentSetting;
use App\Services\Payments\CentralBankRatesService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use Throwable;

class PaymentSettingsController extends Controller
{
    public function index(CentralBankRatesService $centralBank): JsonResponse
    {
        $settings = PaymentSetting::query()->findOrFail(1);
        $referenceRates = null;
        $referenceRatesUnavailable = false;

        try {
            $referenceRates = $centralBank->currentRates();
        } catch (Throwable $exception) {
            Log::notice('Central Bank reference rates are unavailable.', [
                'exception' => $exception::class,
            ]);

            $referenceRatesUnavailable = true;
        }

        return response()->json([
            'settings' => [
                'usd_uzs_rate' => (string) $settings->usd_uzs_rate,
                'usd_kzt_rate' => (string) $settings->usd_kzt_rate,
            ],
            'referenceRates' => $referenceRates,
            'referenceRatesUnavailable' => $referenceRatesUnavailable,
        ]);
    }

    public function update(UpdatePaymentSettingsRequest $request): JsonResponse
    {
        $settings = PaymentSetting::query()->findOrFail(1);
        $settings->forceFill([
            ...$request->validated(),
            'updated_by_user_id' => $request->user()->id,
        ])->save();

        return response()->json(['settings' => [
            'usd_uzs_rate' => (string) $settings->usd_uzs_rate,
            'usd_kzt_rate' => (string) $settings->usd_kzt_rate,
        ]]);
    }
}
