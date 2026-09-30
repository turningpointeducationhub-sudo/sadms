import { Prisma } from '@prisma/client';

/**
 * Decimal arithmetic helpers.
 *
 * All money and weight maths runs through Prisma.Decimal rather than JS
 * numbers. `0.1 + 0.2 !== 0.3` is not an abstract concern here: across
 * thousands of invoice lines it produces invoices that are off by paise and
 * a reconciliation nobody can explain.
 */

export type Numeric = Prisma.Decimal | number | string | null | undefined;

export function dec(value: Numeric): Prisma.Decimal {
  if (value === null || value === undefined || value === '') return new Prisma.Decimal(0);

  return value instanceof Prisma.Decimal ? value : new Prisma.Decimal(value);
}

/** Round to 2 decimals, half-up — the convention on Indian tax invoices. */
export function money(value: Numeric): Prisma.Decimal {
  return dec(value).toDecimalPlaces(2, Prisma.Decimal.ROUND_HALF_UP);
}

/** Weight/quantity carries 3 decimals: grams matter when targets are in KG. */
export function weight(value: Numeric): Prisma.Decimal {
  return dec(value).toDecimalPlaces(3, Prisma.Decimal.ROUND_HALF_UP);
}

export function add(...values: Numeric[]): Prisma.Decimal {
  return values.reduce<Prisma.Decimal>((total, value) => total.plus(dec(value)), new Prisma.Decimal(0));
}

export function sub(a: Numeric, b: Numeric): Prisma.Decimal {
  return dec(a).minus(dec(b));
}

export function mul(a: Numeric, b: Numeric): Prisma.Decimal {
  return dec(a).times(dec(b));
}

export function div(a: Numeric, b: Numeric): Prisma.Decimal {
  const divisor = dec(b);

  return divisor.isZero() ? new Prisma.Decimal(0) : dec(a).dividedBy(divisor);
}

export function percentOf(value: Numeric, percent: Numeric): Prisma.Decimal {
  return money(mul(dec(value), div(dec(percent), 100)));
}

/** Safe percentage — returns 0 rather than NaN/Infinity when the base is 0. */
export function percentage(part: Numeric, whole: Numeric): number {
  const base = dec(whole);
  if (base.isZero()) return 0;

  return dec(part).dividedBy(base).times(100).toDecimalPlaces(2).toNumber();
}

export function isZero(value: Numeric): boolean {
  return dec(value).isZero();
}

export function gt(a: Numeric, b: Numeric): boolean {
  return dec(a).greaterThan(dec(b));
}

export function gte(a: Numeric, b: Numeric): boolean {
  return dec(a).greaterThanOrEqualTo(dec(b));
}

export function lt(a: Numeric, b: Numeric): boolean {
  return dec(a).lessThan(dec(b));
}

export function toNumber(value: Numeric): number {
  return dec(value).toNumber();
}

/**
 * Invoice round-off: the difference between the exact total and the nearest
 * rupee. Printed as its own line on Indian tax invoices, so it is returned
 * rather than silently absorbed.
 */
export function roundOff(total: Numeric): { rounded: Prisma.Decimal; difference: Prisma.Decimal } {
  const exact = money(total);
  const rounded = exact.toDecimalPlaces(0, Prisma.Decimal.ROUND_HALF_UP);

  return { rounded, difference: money(rounded.minus(exact)) };
}
