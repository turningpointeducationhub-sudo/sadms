<?php declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Auth;
use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Domain\DriverPortalService;

/**
 * Driver Portal — Vehicle Planning Phase 5D (read) + Phase 6B (delivery
 * actions). The Driver's own HTTP boundary, entirely separate from
 * VehiclePlanController (Admin).
 *
 * DRIVER only, every verb, matching the route table's own role gate exactly
 * — see VehiclePlanController's own docblock for why Auth::requireRole() is
 * still called explicitly here as a second gate even though the route
 * array already enforces it: production's front controller lives outside
 * this app's own src/ tree and so cannot be relied on as the only check a
 * local reader can verify.
 *
 * Every write method below is a thin shell: validate the request shape,
 * then hand off to DriverPortalService, which owns every actual
 * authorization/ownership/lock/idempotency/transaction decision. This
 * class never touches Auth::role()-widening logic, never calls
 * OrderService directly, and never builds its own SQL — the generic
 * /orders/{id}/status endpoint (OrderController) and its
 * OrderStatus::PERMITTED_BY_ROLE map are both completely untouched by
 * Phase 6B; a Driver's only path to changing an order's status is through
 * the narrow, purpose-built methods this controller calls.
 */
final class DriverPortalController
{
    public function index(Request $request): never
    {
        Auth::requireRole('DRIVER');

        Response::json(DriverPortalService::listAssignedPlans());
    }

    public function show(Request $request, array $params): never
    {
        Auth::requireRole('DRIVER');

        Response::json(DriverPortalService::planDetail($params['id']));
    }

    public function arrived(Request $request, array $params): never
    {
        Auth::requireRole('DRIVER');

        $data = Validator::validate($request->all(), [
            'idempotencyKey' => 'required|uuid',
        ]);

        Response::json(DriverPortalService::recordArrival(
            $params['id'], $params['stopId'], (string) $data['idempotencyKey']
        ));
    }

    public function delivered(Request $request, array $params): never
    {
        Auth::requireRole('DRIVER');

        $data = Validator::validate($request->all(), [
            'idempotencyKey' => 'required|uuid',
            'recipientName' => 'nullable|string|max:160',
            'recipientPhone' => 'nullable|string|max:15',
            'notes' => 'nullable|string|max:500',
            // Vehicle Planning Phase 6E3A — structured POD evidence
            // exceptions, replacing the Phase 6E2 magic-string-in-notes
            // convention. Shape only here (bool/length) — the actual
            // "reason required exactly when its flag is true" cross-field
            // rule is a business rule, asserted in
            // DriverPortalService::assertExceptionPayloadValid(), the same
            // split this class's own docblock already establishes for every
            // other write method.
            'photoExceptionFlag' => 'nullable|bool',
            'photoExceptionReason' => 'nullable|string|max:200',
            'signatureExceptionFlag' => 'nullable|bool',
            'signatureExceptionReason' => 'nullable|string|max:200',
        ]);

        $idempotencyKey = (string) $data['idempotencyKey'];
        unset($data['idempotencyKey']);

        // Vehicle Planning Phase 7C — the quantity-aware `items` array.
        // Validator::validate() only ever returns whitelisted scalar
        // fields (by design — see that class's own docblock on mass-
        // assignment safety) and has no per-element array-shape rule, so
        // `items` is read directly from the raw request body here and
        // handed to DriverPortalService::assertAndNormalizeItemsPayload()
        // for the actual validation — the same split this controller
        // already uses for every other cross-field/complex rule (e.g. the
        // POD exception fields' "reason required exactly when flag is
        // true" business rule, asserted in DriverPortalService, not here).
        // Absent from the request body entirely (every currently-deployed
        // Phase 6E2 Driver UI call): $data gets no `items` key at all,
        // and DriverPortalService::deliverOrder() takes the exact original
        // legacy branch, unchanged.
        $items = $request->all()['items'] ?? null;
        if ($items !== null) {
            $data['items'] = $items;
        }

        Response::json(DriverPortalService::deliverOrder($params['id'], $params['orderId'], $idempotencyKey, $data));
    }

    public function failed(Request $request, array $params): never
    {
        Auth::requireRole('DRIVER');

        $data = Validator::validate($request->all(), [
            'idempotencyKey' => 'required|uuid',
            'reason' => 'required|in:' . implode(',', DriverPortalService::FAILURE_REASONS),
            'notes' => 'nullable|string|max:500',
        ]);

        Response::json(DriverPortalService::failOrder(
            $params['id'], $params['orderId'], (string) $data['idempotencyKey'],
            (string) $data['reason'], $data['notes'] ?? null
        ));
    }

    public function skipped(Request $request, array $params): never
    {
        Auth::requireRole('DRIVER');

        $data = Validator::validate($request->all(), [
            'idempotencyKey' => 'required|uuid',
            'reason' => 'nullable|in:' . implode(',', DriverPortalService::FAILURE_REASONS),
            'notes' => 'nullable|string|max:500',
        ]);

        Response::json(DriverPortalService::skipOrder(
            $params['id'], $params['orderId'], (string) $data['idempotencyKey'],
            $data['reason'] ?? null, $data['notes'] ?? null
        ));
    }

    /**
     * P21 — POST /driver/vehicle-plans/{id}/orders/{orderId}/delivery-quote. Read-only: the server's own quantities,
     * values and amount due for the outcome the driver is reviewing. Nothing is written.
     */
    public function deliveryQuote(Request $request, array $params): never
    {
        Auth::requireRole('DRIVER');

        Response::json(DriverPortalService::deliveryQuote($params['id'], $params['orderId'], $request->all()));
    }

    /**
     * P21 — POST /driver/vehicle-plans/{id}/orders/{orderId}/complete-delivery. The confirmed Full / Partial / Cancel
     * Delivery with its payment choice, in one transaction. Identity and amounts are always the server's own.
     */
    public function completeDelivery(Request $request, array $params): never
    {
        Auth::requireRole('DRIVER');

        $data = Validator::validate($request->all(), [
            'idempotencyKey' => 'required|uuid',
            'recipientName' => 'nullable|string|max:160',
            'notes' => 'nullable|string|max:500',
            'photoExceptionFlag' => 'nullable|bool',
            'photoExceptionReason' => 'nullable|string|max:200',
            'signatureExceptionFlag' => 'nullable|bool',
            'signatureExceptionReason' => 'nullable|string|max:200',
        ]);

        Response::json(DriverPortalService::completeDelivery(
            $params['id'], $params['orderId'], (string) $data['idempotencyKey'], $request->all()
        ));
    }
}
