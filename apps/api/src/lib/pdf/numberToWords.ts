/**
 * Amount in words, Indian numbering system.
 *
 * Not decoration: an amount in words is expected on an Indian tax invoice and
 * is what a bank or an auditor reads when the figures are disputed. The
 * grouping is lakh/crore (1,23,45,678), not the Western thousand/million, so
 * a generic library gets this wrong.
 *
 *   1234.50 -> "Rupees One Thousand Two Hundred Thirty Four and Fifty Paise Only"
 */

const ONES = [
  '', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine',
  'Ten', 'Eleven', 'Twelve', 'Thirteen', 'Fourteen', 'Fifteen', 'Sixteen',
  'Seventeen', 'Eighteen', 'Nineteen',
];

const TENS = ['', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety'];

/** Converts 0–99. */
function twoDigits(value: number): string {
  if (value < 20) return ONES[value]!;

  const tens = TENS[Math.floor(value / 10)]!;
  const ones = ONES[value % 10]!;

  return ones ? `${tens} ${ones}` : tens;
}

/** Converts 0–999. */
function threeDigits(value: number): string {
  const hundreds = Math.floor(value / 100);
  const remainder = value % 100;

  const parts: string[] = [];
  if (hundreds > 0) parts.push(`${ONES[hundreds]} Hundred`);
  if (remainder > 0) parts.push(twoDigits(remainder));

  return parts.join(' ');
}

/**
 * Whole number to words using crore / lakh / thousand grouping.
 * Handles up to 99,99,99,999 — well beyond any realistic invoice.
 */
export function numberToWords(value: number): string {
  const amount = Math.floor(Math.abs(value));

  if (amount === 0) return 'Zero';

  const crore = Math.floor(amount / 10_000_000);
  const lakh = Math.floor((amount % 10_000_000) / 100_000);
  const thousand = Math.floor((amount % 100_000) / 1000);
  const rest = amount % 1000;

  const parts: string[] = [];

  if (crore > 0) parts.push(`${threeDigits(crore)} Crore`);
  if (lakh > 0) parts.push(`${threeDigits(lakh)} Lakh`);
  if (thousand > 0) parts.push(`${threeDigits(thousand)} Thousand`);
  if (rest > 0) parts.push(threeDigits(rest));

  return parts.join(' ');
}

/**
 * Full currency phrase for an invoice footer.
 *
 * Paise are rounded rather than truncated, so the words always agree with the
 * printed figure — a mismatch between the two is exactly what an auditor
 * queries.
 */
export function amountInWords(value: number): string {
  const negative = value < 0;
  const absolute = Math.abs(value);

  const rupees = Math.floor(absolute);
  const paise = Math.round((absolute - rupees) * 100);

  // Rounding .995 upward can carry into the rupee, e.g. 9.999 -> 10.00.
  const carriedRupees = paise === 100 ? rupees + 1 : rupees;
  const carriedPaise = paise === 100 ? 0 : paise;

  const parts = [negative ? 'Minus Rupees' : 'Rupees', numberToWords(carriedRupees)];

  if (carriedPaise > 0) {
    parts.push('and', twoDigits(carriedPaise), 'Paise');
  }

  parts.push('Only');

  return parts.join(' ');
}
