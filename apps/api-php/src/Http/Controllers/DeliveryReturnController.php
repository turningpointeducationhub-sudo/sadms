<?php declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Auth;
use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Domain\DeliveryReturnService;

/**
 * Vehicle Planning Phase 7F2 — the HTTP boundary for physical rejected-
 * return / write-off confirmation. Every business rule (event-item
 * ownership, authoritative pending-return calculation, idempotency,
 * stock mutation, return_status roll-up, audit) lives in
 * DeliveryReturnService; this class only enforces the role gate,
 * validates/normalizes scalar request fields, and shapes the response —
 * the same split DeliveryReconciliationController::closeRemaining()
 * already established for the structurally identical shape (a top-level
 * reason/idempotencyKey plus a raw, service-validated `items` array).
 *
 * A separate controller from DeliveryReconciliationController on purpose,
 * mirroring DeliveryReturnService's own separation from
 * DeliveryReconciliationService — this action mutates real inventory, a
 * different transactional concern from that controller's read/closure
 * actions.
 *
 * SUPER_ADMIN only — matching every other delivery-reconciliation Admin
 * action. Auth::requireRole() here is a second, explicit gate beyond the
 * route table, same reasoning every other controller in this codebase
 * already documents.
 */
final class DeliveryReturnController
{
    /**
     * POST /orders/{id}/delivery-reconciliation/returns
     *
     * `items` is read directly from the raw request body and handed to
     * DeliveryReturnService::receiveReturn() for its own per-item shape
     * validation — Validator::validate() only ever returns whitelisted
     * scalar fields and has no per-element array-shape rule, the same
     * split closeRemaining() already established for its own `items`.
     */
    public function receiveReturn(Request $request, array $params): never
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

        // P28b — optional receiving godown (defaults server-side to the trip's own godown).
        $godown = isset($raw['receivingGodownId']) && is_string($raw['receivingGodownId']) ? $raw['receivingGodownId'] : null;

        Response::json(DeliveryReturnService::receiveReturn(
            $params['id'], (string) $data['reason'], $raw['items'] ?? null, (string) $data['idempotencyKey'], $godown
        ));
    }
}
