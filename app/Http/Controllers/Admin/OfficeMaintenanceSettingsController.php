<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UpdateOfficeMaintenanceSettingsRequest;
use App\Services\OfficeMaintenanceService;
use Illuminate\Http\JsonResponse;

final class OfficeMaintenanceSettingsController extends Controller
{
    public function index(OfficeMaintenanceService $maintenance): JsonResponse
    {
        return response()->json([
            'settings' => $maintenance->configuration(),
        ]);
    }

    public function update(
        UpdateOfficeMaintenanceSettingsRequest $request,
        OfficeMaintenanceService $maintenance,
    ): JsonResponse {
        $data = $request->validated();

        $maintenance->updateConfiguration(
            $request->boolean('enabled'),
            $data['message'] ?? null,
            $request->user()?->id,
        );

        return response()->json(['settings' => $maintenance->configuration()]);
    }
}
