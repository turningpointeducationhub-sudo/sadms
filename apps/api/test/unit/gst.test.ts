import { describe, expect, it } from 'vitest';
import { gstinCheckDigit, isValidGstin, isValidPan, panFromGstin, stateCodeFromGstin } from '@sfa/shared';
import { computeLineTax, isInterStateSupply, sumTaxBreakdowns } from '../../src/lib/gst';
import { toNumber } from '../../src/lib/money';

describe('GSTIN validation', () => {
  it('accepts real GSTINs whose check digit is correct', () => {
    // Both are genuine, well-formed registrations.
    expect(isValidGstin('27AAPFU0939F1ZV')).toBe(true);
    expect(isValidGstin('24AAACC1206D1ZM')).toBe(true);
  });

  it('rejects a GSTIN that looks valid but fails the checksum', () => {
    // This is the whole reason the checksum exists: the string matches the
    // format exactly and would sail past a regex-only check, then be rejected
    // by the GST portal months later at filing time.
    expect('29AAGCB7383J1ZN').toMatch(/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/);
    expect(isValidGstin('29AAGCB7383J1ZN')).toBe(false);
  });

  it('rejects a single transposed character', () => {
    expect(isValidGstin('27AAPFU0939F1ZV')).toBe(true);
    expect(isValidGstin('27AAPFU0939F1ZX')).toBe(false);
  });

  it('rejects malformed input without throwing', () => {
    for (const value of ['', '27', 'not-a-gstin', '27AAPFU0939F1Z', '27AAPFU0939F1ZVX']) {
      expect(isValidGstin(value)).toBe(false);
    }
  });

  it('rejects an unassigned state code', () => {
    // 99 is not a notified state, so no check digit can make it valid.
    const candidate = `99AAPFU0939F1Z${gstinCheckDigit('99AAPFU0939F1Z')}`;
    expect(isValidGstin(candidate)).toBe(false);
  });

  it('computes a check digit that round-trips', () => {
    const body = '27ABCDE1234F1Z';
    expect(isValidGstin(body + gstinCheckDigit(body))).toBe(true);
  });

  it('extracts the state and the embedded PAN', () => {
    expect(stateCodeFromGstin('27AAPFU0939F1ZV')).toBe('27');
    expect(stateCodeFromGstin('24AAACC1206D1ZM')).toBe('24');
    expect(panFromGstin('27AAPFU0939F1ZV')).toBe('AAPFU0939F');
    // A PAN cannot be trusted out of an invalid GSTIN.
    expect(panFromGstin('29AAGCB7383J1ZN')).toBeNull();
  });

  it('validates PAN format', () => {
    expect(isValidPan('AAPFU0939F')).toBe(true);
    expect(isValidPan('AAPFU0939')).toBe(false);
    expect(isValidPan('12345ABCDE')).toBe(false);
  });
});

describe('line tax computation', () => {
  it('backs tax OUT of a tax-inclusive price', () => {
    // 118 inclusive of 18% must be 100 taxable + 18 tax, NOT 118 + 21.24.
    // Getting this backwards overcharges every customer by the tax rate.
    const result = computeLineTax({
      quantity: 1,
      unitPrice: 118,
      taxRate: 18,
      isTaxInclusive: true,
      isInterState: false,
    });

    expect(toNumber(result.taxableAmount)).toBe(100);
    expect(toNumber(result.totalTax)).toBe(18);
    expect(toNumber(result.lineTotal)).toBe(118);
  });

  it('adds tax ON TOP of a tax-exclusive price', () => {
    const result = computeLineTax({
      quantity: 1,
      unitPrice: 100,
      taxRate: 18,
      isTaxInclusive: false,
      isInterState: false,
    });

    expect(toNumber(result.taxableAmount)).toBe(100);
    expect(toNumber(result.totalTax)).toBe(18);
    expect(toNumber(result.lineTotal)).toBe(118);
  });

  it('splits intra-state supply into equal CGST and SGST', () => {
    const result = computeLineTax({
      quantity: 2,
      unitPrice: 118,
      taxRate: 18,
      isTaxInclusive: true,
      isInterState: false,
    });

    expect(toNumber(result.cgstAmount)).toBe(18);
    expect(toNumber(result.sgstAmount)).toBe(18);
    expect(toNumber(result.igstAmount)).toBe(0);
  });

  it('charges IGST and no CGST/SGST on inter-state supply', () => {
    const result = computeLineTax({
      quantity: 1,
      unitPrice: 118,
      taxRate: 18,
      isTaxInclusive: true,
      isInterState: true,
    });

    expect(toNumber(result.igstAmount)).toBe(18);
    expect(toNumber(result.cgstAmount)).toBe(0);
    expect(toNumber(result.sgstAmount)).toBe(0);
  });

  it('keeps CGST + SGST exactly equal to the total when the split is odd', () => {
    // A tax of 12.33 halves to 6.165. If both halves rounded independently the
    // invoice would be a paisa out; the remainder is given to SGST instead.
    const result = computeLineTax({
      quantity: 1,
      unitPrice: 80.83,
      taxRate: 18,
      isTaxInclusive: false,
      isInterState: false,
    });

    const cgst = toNumber(result.cgstAmount);
    const sgst = toNumber(result.sgstAmount);

    expect(Number((cgst + sgst).toFixed(2))).toBe(toNumber(result.totalTax));
  });

  it('subtracts a discount before computing tax', () => {
    const result = computeLineTax({
      quantity: 1,
      unitPrice: 200,
      discountAmount: 82,
      taxRate: 18,
      isTaxInclusive: true,
      isInterState: false,
    });

    expect(toNumber(result.taxableAmount)).toBe(100);
    expect(toNumber(result.lineTotal)).toBe(118);
  });

  it('handles a zero-rated product', () => {
    const result = computeLineTax({
      quantity: 3,
      unitPrice: 50,
      taxRate: 0,
      isTaxInclusive: true,
      isInterState: false,
    });

    expect(toNumber(result.taxableAmount)).toBe(150);
    expect(toNumber(result.totalTax)).toBe(0);
    expect(toNumber(result.lineTotal)).toBe(150);
  });

  it('applies compensation cess on top of GST', () => {
    const result = computeLineTax({
      quantity: 1,
      unitPrice: 100,
      taxRate: 28,
      cessRate: 12,
      isTaxInclusive: false,
      isInterState: false,
    });

    expect(toNumber(result.taxableAmount)).toBe(100);
    expect(toNumber(result.cessAmount)).toBe(12);
    expect(toNumber(result.totalTax)).toBe(40);
  });

  it('backs out both GST and cess from an inclusive price', () => {
    // 140 inclusive of 28% GST + 12% cess -> taxable 100.
    const result = computeLineTax({
      quantity: 1,
      unitPrice: 140,
      taxRate: 28,
      cessRate: 12,
      isTaxInclusive: true,
      isInterState: false,
    });

    expect(toNumber(result.taxableAmount)).toBe(100);
    expect(toNumber(result.lineTotal)).toBe(140);
  });
});

describe('order-level totals', () => {
  it('sums line breakdowns without drift', () => {
    const lines = [33.33, 66.67, 0.01].map((price) =>
      computeLineTax({
        quantity: 1,
        unitPrice: price,
        taxRate: 18,
        isTaxInclusive: false,
        isInterState: false,
      }),
    );

    const total = sumTaxBreakdowns(lines);

    expect(toNumber(total.taxableAmount)).toBe(100.01);
    // Summing Decimals must not accumulate float error across many lines.
    expect(toNumber(total.lineTotal)).toBe(
      Number((toNumber(total.taxableAmount) + toNumber(total.totalTax)).toFixed(2)),
    );
  });
});

describe('place of supply', () => {
  it('is intra-state only when supplier and delivery states match', () => {
    expect(isInterStateSupply('27', '27')).toBe(false);
    expect(isInterStateSupply('27', '24')).toBe(true);
  });
});
