<?php declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Auth;
use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Domain\DeliveryReconciliationService;

/**
 * Vehicle Planning Phase 7E1 — the HTTP boundary for Admin delivery
 * reconciliation, extended by Phase 7E4 with exactly one write action:
 * closeRemaining() (permanent shortfall closure). Every business rule
 * (quantity aggregation, resolution-state derivation, attempt-history
 * assembly, closure preconditions/idempotency/validation) lives in
 * DeliveryReconciliationService; this class only enforces the role gate,
 * validates/normalizes scalar request fields, and shapes the response — the
 * same split every other controller in this codebase already follows.
 *
 * SUPER_ADMIN only, no DRIVER/SALES_EXECUTIVE access on either action —
 * matching every other order/delivery Admin-facing route (PodEvidenceController's
 * own adminEvidenceForOrder/adminEvidenceForOrderOnly are the direct
 * precedent for show(); VehiclePlanController::releaseForReplan() is the
 * direct precedent for closeRemaining()'s own shape). Auth::requireRole()
 * is called here as a second, explicit gate beyond the route table, same
 * reasoning those controllers document.
 */
final class DeliveryReconciliationController
{
    public function show(Request $request, array $params): never
    {
        Auth::requireRole('SUPER_ADMIN');

        Response::json(DeliveryReconciliationService::forOrder($params['id']));
    }

    /**
     * Vehicle Planning Phase 7E4 — POST /orders/{id}/delivery-reconciliation/close-remaining.
     *
     * `items` is read directly from the raw request body and handed to
     * DeliveryReconciliationService::closeRemaining() for the actual
     * per-item shape validation — the same split DriverPortalController::
     * delivered() already established for its own `items` array (Validator::
     * validate() only ever returns whitelisted scalar fields and has no
     * per-element array-shape rule).
     */
    public function closeRemaining(Request $request, array $params): never
    {
        Auth::requireRole('SUPER_ADMIN');

        $raw = $request->all();
        if (isset($raw['reason']) && is_string($raw['reason'])) {
            $raw['reason'] = trim($raw['reason']);
        }
        $data = Validator::validate($raw, [
            'reason' => 'required|string|max:500',
            'idempotencyKey' => 'required|string',
        ]);

        Response::json(DeliveryReconciliationService::closeRemaining(
            $params['id'], (string) $data['reason'], $raw['items'] ?? null, (string) $data['idempotencyKey']
        ));
    }
}
