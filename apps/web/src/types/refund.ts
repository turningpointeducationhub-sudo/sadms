/**
 * 2026-09-25 refund register — a completed, EXTERNAL cash/bank payout,
 * recorded after the fact. No payment gateway, no transfer initiated by
 * this app. Mirrored exactly against RefundService's real return shape
 * (apps/api-php/src/Domain/RefundService.php) — same discipline
 * creditNote.ts's own doc comment states, never guessed.
 *
 * Every monetary field is a `number` for the same reason creditNote.ts's
 * fields are: the backend converts DECIMAL -> float via Money::toFloat()
 * before it ever reaches JSON (FRONTEND_MONEY_CALCULATION_ALLOWED=NO
 * applies here identically — this file/its components perform zero money
 * arithmetic).
 */

export type RefundMethod = 'CASH' | 'BANK_TRANSFER';
export type RefundStatus = 'active' | 'corrected';

export interface RefundRecordedBy {
  id: string;
  name: string;
}

/** One row of GET /orders/{id}/credit-notes' `refunds[]` — identical shape to POST /orders/{id}/refunds' success response. */
export interface RefundEntry {
  id: string;
  tenantId: string;
  orderId: string;
  retailerId: string;
  creditNoteId: string | null;
  /** Null only for a legacy row predating the credit-note linkage, or the structurally-unreachable case RefundService.php's own doc comment describes. */
  creditNoteNumber: string | null;
  amount: number;
  payoutDate: string;
  method: RefundMethod;
  /** The actual payout's cash-voucher number / bank transaction reference, stored normalized (trimmed, spaces collapsed, upper-case). Null only on a record written before references became required. */
  reference: string | null;
  notes: string | null;
  recordedBy: RefundRecordedBy | null;
  recordedAt: string;
  idempotencyKey: string;
  correctedAt: string | null;
  correctedBy: RefundRecordedBy | null;
  correctionReason: string | null;
  /** Set only on a replacement row created by a correction with a replacement supplied — points back at the row it replaces. */
  supersedesRefundId: string | null;
  createdAt: string;
  /** 'active' = counts toward completedRefundAmount; 'corrected' = excluded (a recording mistake, not a claim the payout didn't happen — see the backend's own doc comment on why this is never called a "reversal"). */
  status: RefundStatus;
}

/** POST /orders/{id}/refunds request body. */
export interface RecordRefundRequest {
  amount: string;
  payoutDate: string;
  method: RefundMethod;
  /** Required (2026-09-26): the actual payout's cash-voucher number or bank transaction reference. */
  reference: string;
  notes: string | null;
  creditNoteId: string | null;
  idempotencyKey: string;
}

/** POST /orders/{id}/refunds success response. */
export interface RecordRefundResponse {
  refund: RefundEntry;
}

/** POST /orders/{id}/refunds/{refundId}/correct request body. `replacement` omitted/null = void-only, nothing new recorded. */
export interface CorrectRefundRequest {
  correctionReason: string;
  replacement: RecordRefundRequest | null;
}

/** POST /orders/{id}/refunds/{refundId}/correct success response. */
export interface CorrectRefundResponse {
  corrected: RefundEntry;
  replacement: RefundEntry | null;
}
