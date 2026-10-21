<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\OfficeMaintenanceService;

/** Whether the partner office is closed for bonus settlement, and the notice to show. */
final class MaintenanceController extends Controller
{
    /** @return array{enabled: bool, message: string|null} */
    public function show(OfficeMaintenanceService $maintenance): array
    {
        $enabled = $maintenance->isEnabled();

        return ['enabled' => $enabled, 'message' => $enabled ? $maintenance->message() : null];
    }
}
