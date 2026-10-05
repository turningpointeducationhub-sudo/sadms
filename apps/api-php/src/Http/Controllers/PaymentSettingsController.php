<?php declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Auth;
use App\Core\Request;
use App\Core\Response;
use App\Domain\PaymentSettings;

/**
 * P21 — GET/PATCH /payment-settings: the calling tenant's business UPI ID and payee name (no id in the URL, so no
 * cross-tenant surface). SUPER_ADMIN only, at the route and here. Drivers receive these details only inside their own
 * delivery quote (DriverPortalService::buildDeliveryQuote), for their own tenant.
 */
final class PaymentSettingsController
{
    public function show(Request $request): never
    {
        Auth::requireRole('SUPER_ADMIN');

        Response::json(PaymentSettings::forTenant(Auth::tenantId()));
    }

    public function update(Request $request): never
    {
        Auth::requireRole('SUPER_ADMIN');
        $input = $request->all();

        Response::json(PaymentSettings::save(Auth::tenantId(), $input['upiId'] ?? null, $input['payeeName'] ?? null));
    }
}
