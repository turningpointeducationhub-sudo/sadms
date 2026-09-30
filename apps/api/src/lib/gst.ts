import { Prisma } from '@prisma/client';
import { add, dec, div, money, mul, Numeric, sub } from './money';

/**
 * GST computation.
 *
 * Kept in one place because the same rules are needed by order totals,
 * invoices, credit notes and the GSTR-1 export. Duplicating them is how a
 * system ends up with an order total that disagrees with its own invoice.
 */

export interface TaxBreakdown {
  taxableAmount: Prisma.Decimal;
  cgstAmount: Prisma.Decimal;
  sgstAmount: Prisma.Decimal;
  igstAmount: Prisma.Decimal;
  cessAmount: Prisma.Decimal;
  totalTax: Prisma.Decimal;
  lineTotal: Prisma.Decimal;
}

export interface LineTaxInput {
  quantity: Numeric;
  unitPrice: Numeric;
  discountAmount?: Numeric;
  taxRate: Numeric;
  cessRate?: Numeric;
  /** True when unitPrice already includes GST — standard for Indian FMCG. */
  isTaxInclusive: boolean;
  /** Intra-state supply splits into CGST+SGST; inter-state charges IGST. */
  isInterState: boolean;
}

/**
 * Compute tax for a single order line.
 *
 * The inclusive case is the subtle one: when a price already contains GST,
 * the taxable value must be *backed out* (amount x 100 / (100 + rate)) rather
 * than having tax added on top. Getting this wrong overcharges every customer
 * by the tax rate and is invisible until someone reconciles a GSTR-1.
 */
export function computeLineTax(input: LineTaxInput): TaxBreakdown {
  const gross = money(mul(input.quantity, input.unitPrice));
  const discount = money(input.discountAmount ?? 0);
  const netAmount = money(sub(gross, discount));

  const rate = dec(input.taxRate);
  const cessRate = dec(input.cessRate ?? 0);
  const combinedRate = add(rate, cessRate);

  const taxableAmount = input.isTaxInclusive
    ? money(div(mul(netAmount, 100), add(100, combinedRate)))
    : netAmount;

  const gstAmount = money(mul(taxableAmount, div(rate, 100)));
  const cessAmount = money(mul(taxableAmount, div(cessRate, 100)));

  let cgstAmount = new Prisma.Decimal(0);
  let sgstAmount = new Prisma.Decimal(0);
  let igstAmount = new Prisma.Decimal(0);

  if (input.isInterState) {
    igstAmount = gstAmount;
  } else {
    // Halve, then give the rounding remainder to SGST so the two halves
    // always reconstruct the total exactly.
    cgstAmount = money(div(gstAmount, 2));
    sgstAmount = money(sub(gstAmount, cgstAmount));
  }

  const totalTax = add(gstAmount, cessAmount);

  return {
    taxableAmount,
    cgstAmount,
    sgstAmount,
    igstAmount,
    cessAmount,
    totalTax,
    lineTotal: money(add(taxableAmount, totalTax)),
  };
}

/** Sum line breakdowns into an order/invoice level total. */
export function sumTaxBreakdowns(lines: TaxBreakdown[]): TaxBreakdown {
  return lines.reduce<TaxBreakdown>(
    (total, line) => ({
      taxableAmount: add(total.taxableAmount, line.taxableAmount),
      cgstAmount: add(total.cgstAmount, line.cgstAmount),
      sgstAmount: add(total.sgstAmount, line.sgstAmount),
      igstAmount: add(total.igstAmount, line.igstAmount),
      cessAmount: add(total.cessAmount, line.cessAmount),
      totalTax: add(total.totalTax, line.totalTax),
      lineTotal: add(total.lineTotal, line.lineTotal),
    }),
    {
      taxableAmount: new Prisma.Decimal(0),
      cgstAmount: new Prisma.Decimal(0),
      sgstAmount: new Prisma.Decimal(0),
      igstAmount: new Prisma.Decimal(0),
      cessAmount: new Prisma.Decimal(0),
      totalTax: new Prisma.Decimal(0),
      lineTotal: new Prisma.Decimal(0),
    },
  );
}

/**
 * Place of supply decides the tax split. Comparing the supplier's state with
 * the delivery state is the whole rule.
 */
export function isInterStateSupply(supplierStateCode: string, deliveryStateCode: string): boolean {
  return supplierStateCode !== deliveryStateCode;
}
