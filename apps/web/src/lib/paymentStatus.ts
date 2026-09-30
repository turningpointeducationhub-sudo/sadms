/**
 * The order's settlement (financial) status — orders.payment_status, computed
 * on the server only by OrderFinancialPosition::settlementStatus() and kept in
 * sync by every payment, reversal, credit-note and refund write (2026-09-26).
 * Separate from the order/delivery status. The screen never derives it.
 *
 *   UNPAID      something left to collect, nothing retained
 *   PARTIAL     something left to collect, some money retained
 *   PAID        nothing left to collect, money retained covers it
 *   REFUND_DUE  money is owed back to the retailer
 *   CREDITED    credit notes reduced the invoice to zero; nothing was collected
 */
export type PaymentStatus = 'UNPAID' | 'PARTIAL' | 'PAID' | 'REFUND_DUE' | 'CREDITED';

export const PAYMENT_STATUS_TONE: Record<PaymentStatus, 'neutral' | 'warning' | 'success' | 'danger' | 'info'> = {
  UNPAID: 'neutral',
  PARTIAL: 'warning',
  PAID: 'success',
  REFUND_DUE: 'danger',
  CREDITED: 'info',
};

/** Badge text. The original three keep exactly the text they always showed. */
export const PAYMENT_STATUS_LABEL: Record<PaymentStatus, string> = {
  UNPAID: 'UNPAID',
  PARTIAL: 'PARTIAL',
  PAID: 'PAID',
  REFUND_DUE: 'REFUND DUE',
  CREDITED: 'CREDITED',
};

/** Filter options (value → human label), in display order. */
export const PAYMENT_STATUS_OPTIONS: Array<{ value: PaymentStatus; label: string }> = [
  { value: 'UNPAID', label: 'Unpaid' },
  { value: 'PARTIAL', label: 'Partial' },
  { value: 'PAID', label: 'Paid' },
  { value: 'REFUND_DUE', label: 'Refund due' },
  { value: 'CREDITED', label: 'Fully credited' },
];

/** An older backend could in principle send something else — never crash the badge. */
export function paymentStatusTone(status: string): 'neutral' | 'warning' | 'success' | 'danger' | 'info' {
  return PAYMENT_STATUS_TONE[status as PaymentStatus] ?? 'neutral';
}

export function paymentStatusLabel(status: string): string {
  return PAYMENT_STATUS_LABEL[status as PaymentStatus] ?? status;
}
