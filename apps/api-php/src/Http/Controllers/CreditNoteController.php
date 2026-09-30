<?php declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Auth;
use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Domain\CreditNoteService;

/**
 * Vehicle Planning Phase 7G1 (read) / 7G2 (issue) — the HTTP boundary for
 * credit-note eligibility/history and issuance. Every business rule
 * (creditable quantity, cumulative Model-C monetary allocation, historical
 * integrity guards, idempotency, document numbering, audit) lives in
 * CreditNoteService; this class only enforces the role gate,
 * validates/normalizes scalar request fields, and shapes the response — the
 * same split DeliveryReturnController::receiveReturn() already established
 * for the structurally identical shape (a top-level reason/idempotencyKey
 * plus a raw, service-validated `items` array).
 *
 * SUPER_ADMIN only on both actions, matching every other financial-
 * adjustment Admin action in this codebase.
 */
final class CreditNoteController
{
    public function eligibility(Request $request, array $params): never
    {
        Auth::requireRole('SUPER_ADMIN');

        Response::json(CreditNoteService::eligibilityForOrder($params['id']));
    }

    /**
     * POST /orders/{id}/credit-notes
     *
     * `items` is read directly from the raw request body and handed to
     * CreditNoteService::issue() for its own per-item shape validation —
     * Validator::validate() only ever returns whitelisted scalar fields.
     */
    public function issue(Request $request, array $params): never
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

        Response::json(CreditNoteService::issue(
            $params['id'], (string) $data['reason'], $raw['items'] ?? null, (string) $data['idempotencyKey']
        ));
    }
}
