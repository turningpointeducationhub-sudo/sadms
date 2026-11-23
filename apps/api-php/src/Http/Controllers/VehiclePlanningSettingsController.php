<?php declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Auth;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Domain\OrderService;

/**
 * P35 — GET/PATCH /vehicle-planning-settings: the calling company's "dispatch only through a vehicle plan" switch
 * (no id in the URL, so no cross-company surface). SUPER_ADMIN only, at the route and here. Off by default.
 */
final class VehiclePlanningSettingsController
{
    public function show(Request $request): never
    {
        Auth::requireRole('SUPER_ADMIN');

        Response::json(OrderService::vehiclePlanningSetting(Auth::tenantId()));
    }

    public function update(Request $request): never
    {
        Auth::requireRole('SUPER_ADMIN');
        $required = $request->all()['required'] ?? null;
        if (!is_bool($required)) {
            throw HttpException::validation(['required' => ['Send required as true or false.']]);
        }

        Response::json(OrderService::saveVehiclePlanRequired(Auth::tenantId(), $required));
    }
}
