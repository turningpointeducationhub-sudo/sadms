/**
 * Vehicle Planning Phase 7G1/7G2/7G3B — credit-note eligibility/history and
 * issuance.
 *
 * Mirrored exactly against the real backend return shapes — never guessed:
 *
 *   - CreditNoteEligibility <- CreditNoteService::eligibilityForOrder()
 *     (apps/api-php/src/Domain/CreditNoteService.php)
 *   - IssuedCreditNote      <- CreditNoteService::issue() /
 *     presentCreditNote() (the same shape one entry of
 *     CreditNoteEligibility['creditNotes'] already has)
 *
 * Every monetary/tax/quantity field here is a `number` because the backend
 * already converts every stored DECIMAL string to a float via Money::toFloat()
 * before it ever reaches JSON — this file adds no further transformation,
 * and nothing in this codebase may recompute these values client-side
 * (FRONTEND_MONEY_CALCULATION_ALLOWED=NO, locked Phase 7G3 decision).
 */

import type { RefundEntry } from './refund';

export type CreditNoteStatus = 'DRAFT' | 'ISSUED' | 'CANCELLED';

export interface CreditNoteInvoice {
  invoiceId: string;
  invoiceNumber: string;
  invoiceDate: string;
  isInterState: boolean;
  placeOfSupply: string | null;
}

export interface CreditNotePreview {
  discountAmount: number;
  taxableAmount: number;
  cgstAmount: number;
  sgstAmount: number;
  igstAmount: number;
  cessAmount: number;
  /** The full-remaining-quantity value — see CreditNoteEligibilityItem's own doc comment. */
  totalAmount: number;
}

export interface CreditNoteEligibilityItem {
  orderItemId: string;
  productId: string;
  productName: string;
  sku: string;
  unit: string;
  orderedQty: number;
  permanentlyClosedQty: number;
  alreadyCreditedQty: number;
  creditableQty: number;
  unitPrice: number;
  taxRate: number;
  cessRate: number;
  /**
   * The server's preview IF the entire currently-creditable remaining
   * quantity were credited right now — NOT a preview for an arbitrary
   * smaller quantity the Admin might select. The UI must never present
   * `creditablePreview.totalAmount` as "the amount for what I selected"
   * unless the selected quantity equals `creditableQty` exactly (see
   * CREDIT_NOTE_PREVIEW_ENDPOINT_REQUIRED=NO, 7G3 decision lock).
   */
  creditablePreview: CreditNotePreview;
}

export interface CreditNoteEligibilityTotals {
  creditableQty: number;
  creditableTaxableAmount: number;
  creditableCgstAmount: number;
  creditableSgstAmount: number;
  creditableIgstAmount: number;
  creditableCessAmount: number;
  creditableTotalAmount: number;
}

export interface CreditNoteFinancialPosition {
  grossInvoiceAmount: number;
  activeCreditNoteAmount: number;
  netReceivableAmount: number;
  paymentsReceived: number;
  /** 2026-09-25 refund register — SUM of completed (non-corrected) refunds for this order. */
  completedRefundAmount: number;
  /** paymentsReceived − completedRefundAmount. The figure outstanding/refundDue are both derived from — see OrderFinancialPosition.php's own doc comment. */
  netMoneyRetainedAmount: number;
  outstandingAmount: number;
  /**
   * @deprecated Kept only for callers written before the refund register existed. Identical to
   * `refundDueAmount` always — same value, same formula, refund-aware. Prefer `refundDueAmount`, the
   * clearly-named field new code should read.
   */
  excessPaidAmount: number;
  /** max(netMoneyRetainedAmount − netReceivableAmount, 0) — what SADMS still owes this retailer back. */
  refundDueAmount: number;
}

/** The three inconsistency shapes CreditNoteService::eligibilityForOrder() currently emits — a discriminated union on `type`. */
export type CreditNoteInconsistency =
  | { type: 'OVER_CREDITED'; orderItemId: string; permanentlyClosedQty: number; alreadyCreditedQty: number }
  | { type: 'OVER_CREDITED_AMOUNT'; orderItemId: string; component: string; allowedAmount: number; actualIssuedAmount: number }
  | { type: 'INVOICE_MISSING'; orderId: string };

export interface CreditNoteHistoryItem {
  id: string;
  orderItemId: string;
  deliveryEventItemId: string | null;
  quantity: number;
  rate: number;
  discountAmount: number;
  taxRate: number;
  cessRate: number;
  taxableAmount: number;
  cgstAmount: number;
  sgstAmount: number;
  igstAmount: number;
  cessAmount: number;
  lineTotal: number;
}

/** One row of `creditNotes[]` — also, unwrapped, exactly the shape POST /orders/{id}/credit-notes returns on success (see IssuedCreditNote below). */
export interface CreditNoteHistoryEntry {
  id: string;
  creditNoteNumber: string;
  status: CreditNoteStatus;
  reason: string | null;
  isInterState: boolean;
  placeOfSupply: string | null;
  subtotal: number;
  discountAmount: number;
  taxableAmount: number;
  cgstAmount: number;
  sgstAmount: number;
  igstAmount: number;
  cessAmount: number;
  roundOff: number;
  totalAmount: number;
  createdByUserName: string | null;
  createdAt: string;
  finalizedAt: string | null;
  items: CreditNoteHistoryItem[];
}

/** GET /orders/{id}/credit-notes — CreditNoteService::eligibilityForOrder(). */
export interface CreditNoteEligibility {
  orderId: string;
  orderNumber: string;
  invoice: CreditNoteInvoice | null;
  items: CreditNoteEligibilityItem[];
  totals: CreditNoteEligibilityTotals;
  financialPosition: CreditNoteFinancialPosition | null;
  inconsistencies: CreditNoteInconsistency[];
  creditNotes: CreditNoteHistoryEntry[];
  /** 2026-09-25 refund register — RefundService::historyForOrder(), newest first, including corrected rows (full audit trail). Optional only for resilience against an old-backend/new-frontend version mismatch — see RefundSection's own defensive `?? []`. */
  refunds?: RefundEntry[];
  /** Which refund mutations this deployment exposes (Capabilities registry). Absent on an older backend = no refund actions. */
  capabilities?: { closeRemaining?: boolean; receiveReturn?: boolean; releaseForReplan?: boolean; recordRefund?: boolean };
}

/** POST /orders/{id}/credit-notes success response — identical shape to one CreditNoteHistoryEntry. */
export type IssuedCreditNote = CreditNoteHistoryEntry;

/** POST /orders/{id}/credit-notes request body. `quantity` stays a decimal STRING end to end (never a JS number) — see CreditNoteService::assertAndNormalizeCreditItems(), which accepts is_numeric() on either a JSON string or number, and the frontend's own quantity-storage decision (QUANTITY_REQUEST_MODEL). */
export interface IssueCreditNoteRequestItem {
  orderItemId: string;
  quantity: string;
}

export interface IssueCreditNoteRequest {
  reason: string;
  idempotencyKey: string;
  items: IssueCreditNoteRequestItem[];
}
