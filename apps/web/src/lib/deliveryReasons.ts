/**
 * Failed/Skipped reason enum — Vehicle Planning Phase 6B.
 *
 * Mirrored exactly against DriverPortalService::FAILURE_REASONS (the
 * server's own enforcement — this list is a display/UX convenience only,
 * never trusted as validation; the server rejects anything not in its own
 * copy regardless of what this file sends).
 */

export const FAILURE_REASONS = [
  { value: 'SHOP_CLOSED', label: 'Shop closed' },
  { value: 'CUSTOMER_UNAVAILABLE', label: 'Customer unavailable' },
  { value: 'CUSTOMER_REFUSED', label: 'Customer refused' },
  { value: 'ADDRESS_NOT_FOUND', label: 'Address not found' },
  { value: 'GOODS_DAMAGED', label: 'Goods damaged' },
  { value: 'RESCHEDULE_REQUESTED', label: 'Reschedule requested' },
  { value: 'OTHER', label: 'Other' },
] as const;

export function reasonLabel(value: string | null): string | null {
  if (value === null) return null;

  return FAILURE_REASONS.find((r) => r.value === value)?.label ?? value;
}
