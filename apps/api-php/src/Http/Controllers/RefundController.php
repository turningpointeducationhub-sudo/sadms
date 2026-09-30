<?php declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Auth;
use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Domain\RefundService;

/**
 * 2026-09-25 refund register — the HTTP boundary. Every business rule
 * (refund-due recalculation, excessive-amount/duplicate-reference
 * rejection, idempotency, the correction mechanism) lives in RefundService;
 * this class only enforces the role gate and validates/normalizes scalar
 * request fields — the same split CreditNoteController already established
 * for the structurally identical shape.
 *
 * SUPER_ADMIN only on both actions, matching every other financial-
 * adjustment Admin action in this codebase (PaymentService::reverse(),
 * CreditNoteService::issue()).
 */
final class RefundController
{
    /**
     * POST /orders/{id}/refunds
     */
    public function record(Request $request, array $params): never
    {
        Auth::requireRole('SUPER_ADMIN');

        $raw = $request->all();
        foreach (['reference', 'notes'] as $field) {
            if (isset($raw[$field]) && is_string($raw[$field])) {
                $raw[$field] = trim($raw[$field]);
            }
        }

        $data = Validator::validate($raw, [
            'amount' => 'required|number|min:0.01',
            'payoutDate' => 'required|date',
            'method' => 'required|in:CASH,BANK_TRANSFER',
            'reference' => 'required|string|max:120',
            'notes' => 'nullable|string|max:500',
            'creditNoteId' => 'nullable|string|max:36',
            'idempotencyKey' => 'required|string|max:64',
        ]);

        $refund = RefundService::recordCompletedRefund($params['id'], [
            'amount' => (string) $data['amount'],
            'payoutDate' => (string) $data['payoutDate'],
            'method' => (string) $data['method'],
            'reference' => $data['reference'] ?? null,
            'notes' => $data['notes'] ?? null,
            'creditNoteId' => $data['creditNoteId'] ?? null,
            'idempotencyKey' => (string) $data['idempotencyKey'],
        ]);

        Response::created(['refund' => $refund]);
    }

    /**
     * POST /orders/{id}/refunds/{refundId}/correct
     *
     * `replacement` is entirely optional — omitted (or null) means "this
     * row was simply wrong, void it, nothing new to record"; supplied means
     * "void it AND record the right figures as a new row referencing it".
     */
    public function correct(Request $request, array $params): never
    {
        Auth::requireRole('SUPER_ADMIN');

        $raw = $request->all();
        if (isset($raw['correctionReason']) && is_string($raw['correctionReason'])) {
            $raw['correctionReason'] = trim($raw['correctionReason']);
        }

        $data = Validator::validate($raw, [
            'correctionReason' => 'required|string|max:500',
        ]);

        $replacementInput = $raw['replacement'] ?? null;
        $replacement = null;
        if (is_array($replacementInput)) {
            foreach (['reference', 'notes'] as $field) {
                if (isset($replacementInput[$field]) && is_string($replacementInput[$field])) {
                    $replacementInput[$field] = trim($replacementInput[$field]);
                }
            }

            $replacementData = Validator::validate($replacementInput, [
                'amount' => 'required|number|min:0.01',
                'payoutDate' => 'required|date',
                'method' => 'required|in:CASH,BANK_TRANSFER',
                'reference' => 'required|string|max:120',
                'notes' => 'nullable|string|max:500',
                'creditNoteId' => 'nullable|string|max:36',
                'idempotencyKey' => 'required|string|max:64',
            ]);

            $replacement = [
                'amount' => (string) $replacementData['amount'],
                'payoutDate' => (string) $replacementData['payoutDate'],
                'method' => (string) $replacementData['method'],
                'reference' => $replacementData['reference'] ?? null,
                'notes' => $replacementData['notes'] ?? null,
                'creditNoteId' => $replacementData['creditNoteId'] ?? null,
                'idempotencyKey' => (string) $replacementData['idempotencyKey'],
            ];
        }

        $result = RefundService::correctRefund(
            $params['refundId'], (string) $data['correctionReason'], $replacement, $params['id']
        );

        Response::json($result);
    }
}
