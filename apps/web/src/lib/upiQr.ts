import qrcode from 'qrcode-generator';

/**
 * P21 — the business's UPI payment request as a QR code, for the CUSTOMER to scan with their own UPI app.
 * Display only: nothing here records, confirms or verifies a payment (no gateway, no callback).
 *
 * Standard UPI deep link (NPCI "upi://pay"): pa = payee UPI ID, pn = payee name, am = amount (2 decimals, only when the
 * driver has entered a valid amount), cu = INR, tn = note (the order number). Values are percent-encoded, so the text
 * is plain ASCII and safe in QR byte mode even for a Hindi payee name; the UPI ID is server-validated to the VPA shape
 * and kept literal (UPI apps expect "name@bank").
 */
export interface UpiRequest {
  upiId: string;
  payeeName: string;
  /** Validated amount string ("632.81"); omitted from the link when null. */
  amount: string | null;
  note?: string | null;
}

export function buildUpiUri({ upiId, payeeName, amount, note }: UpiRequest): string {
  const params = [`pa=${upiId}`, `pn=${encodeURIComponent(payeeName)}`];
  if (amount !== null) params.push(`am=${Number(amount).toFixed(2)}`);
  params.push('cu=INR');
  if (note) params.push(`tn=${encodeURIComponent(note)}`);

  return `upi://pay?${params.join('&')}`;
}

/** QR modules (true = dark) for `text`, error correction M, smallest version that fits. */
export function qrModules(text: string): boolean[][] {
  const qr = qrcode(0, 'M');
  qr.addData(text, 'Byte');
  qr.make();
  const n = qr.getModuleCount();

  return Array.from({ length: n }, (_, r) => Array.from({ length: n }, (_, c) => qr.isDark(r, c)));
}

/**
 * Copy text: the Clipboard API where the browser allows it (HTTPS / localhost); otherwise select the given read-only
 * input and try the legacy copy command (works on plain-HTTP pages such as the local phone preview on most browsers);
 * otherwise leave the text selected for a manual long-press copy.
 */
export async function copyText(text: string, input: HTMLInputElement | null): Promise<'copied' | 'manual'> {
  if (typeof navigator !== 'undefined' && navigator.clipboard && window.isSecureContext) {
    try {
      await navigator.clipboard.writeText(text);

      return 'copied';
    } catch {
      // fall through to the legacy path
    }
  }
  if (input) {
    input.focus();
    input.select();
    input.setSelectionRange(0, text.length);
    try {
      if (document.execCommand('copy')) return 'copied';
    } catch {
      // not supported — leave it selected
    }
  }

  return 'manual';
}
