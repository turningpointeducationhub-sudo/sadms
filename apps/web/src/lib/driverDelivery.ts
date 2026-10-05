import type { DeliveryQuoteLine } from '@/types/driverPortal';

/**
 * P21 — client-side quantity checks for the Delivered screen. A convenience only, so the driver sees a problem as
 * they type: the server re-validates everything (DriverPortalService::resolveOutcomeQuantities) and is the only
 * source of every amount — no price, tax or balance is ever calculated here.
 */

/** Whole numbers render without ".000"; fractional quantities keep the precision they need (max 3). */
export function formatQty(value: number): string {
  return Number.isInteger(value) ? String(value) : String(Math.round(value * 1000) / 1000);
}

/** Decimal places in a typed quantity, ignoring trailing zeros ("1.50" -> 1). */
function decimalsOf(raw: string): number {
  const dot = raw.indexOf('.');

  return dot === -1 ? 0 : raw.slice(dot + 1).replace(/0+$/, '').length;
}

/** The error for one typed accepted quantity, or null when it is valid for this line. */
export function acceptedQtyError(raw: string, line: Pick<DeliveryQuoteLine, 'eligibleQty' | 'unitDecimals' | 'unit'>): string | null {
  const value = raw.trim();
  if (value === '') return 'Enter how much the customer accepted (0 if none).';
  if (!/^\d+(\.\d+)?$/.test(value)) return 'Enter a number of 0 or more.';
  if (decimalsOf(value) > line.unitDecimals) {
    return line.unitDecimals === 0 ? `${line.unit} is counted in whole numbers.` : `At most ${line.unitDecimals} decimal places for ${line.unit}.`;
  }
  if (Number(value) > line.eligibleQty + 1e-9) return `Cannot be more than ${formatQty(line.eligibleQty)} ${line.unit} on this delivery.`;

  return null;
}

/** Not accepted = eligible − accepted, shown as the driver types (display only; the server calculates its own). */
export function notAcceptedFor(raw: string, line: Pick<DeliveryQuoteLine, 'eligibleQty'>): number | null {
  if (!/^\d+(\.\d+)?$/.test(raw.trim())) return null;
  const rest = Math.round((line.eligibleQty - Number(raw)) * 1000) / 1000;

  return rest < 0 ? null : rest;
}

/** Which outcome the typed quantities actually describe — used to steer the driver, never to switch silently. */
export function partialShape(values: number[], eligible: number[]): 'none' | 'all' | 'partial' {
  const accepted = values.reduce((a, b) => a + b, 0);
  const total = eligible.reduce((a, b) => a + b, 0);
  if (accepted <= 1e-9) return 'none';
  if (Math.abs(total - accepted) <= 1e-9) return 'all';

  return 'partial';
}

/** Today's date in India (yyyy-mm-dd) — the default cheque date. */
export function todayIst(): string {
  return new Date(Date.now() + 5.5 * 3600e3).toISOString().slice(0, 10);
}
