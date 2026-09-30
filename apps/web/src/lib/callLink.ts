/**
 * Safe `tel:` link construction — Vehicle Planning Phase 5D (Call Retailer).
 *
 * No calling API, no recording, no third-party service — a `tel:` URI is
 * just a request to the device's own dialer, identical to what a user
 * taps in any address book. Returns null for anything that isn't a
 * plausible phone number, so the caller can render "Call Unavailable"
 * (or nothing at all) instead of a dead/malformed link.
 */
export function buildTelHref(phone: string | null | undefined): string | null {
  if (!phone) return null;

  const trimmed = phone.trim();
  if (trimmed === '') return null;

  // Strip everything but digits and a single leading '+' — a stray space,
  // hyphen, or parenthesis in the stored value must not break the link.
  const hasPlus = trimmed.startsWith('+');
  const digits = trimmed.replace(/\D/g, '');

  // This codebase's own convention is exact-10-digit Indian mobile numbers
  // (see Validator's `digits:10` rule) — 10 bare digits, or 10+ digits with
  // a country code, are both accepted; anything shorter is not a real
  // number and gets no link.
  if (digits.length < 10) return null;

  return `tel:${hasPlus ? '+' : ''}${digits}`;
}
