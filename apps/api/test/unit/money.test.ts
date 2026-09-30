import { describe, expect, it } from 'vitest';
import { add, dec, div, money, percentage, percentOf, roundOff, sub, toNumber, weight } from '../../src/lib/money';

describe('decimal arithmetic', () => {
  it('adds without float drift', () => {
    // The canonical float failure: 0.1 + 0.2 === 0.30000000000000004.
    // Across thousands of invoice lines this is a real reconciliation problem.
    expect(0.1 + 0.2).not.toBe(0.3);
    expect(toNumber(add(0.1, 0.2))).toBe(0.3);
  });

  it('sums many small amounts exactly', () => {
    const values = Array.from({ length: 100 }, () => 0.07);
    expect(toNumber(add(...values))).toBe(7);
  });

  it('rounds money half-up to two places', () => {
    expect(toNumber(money(1.005))).toBe(1.01);
    expect(toNumber(money(2.675))).toBe(2.68);
    expect(toNumber(money(1.004))).toBe(1.0);
  });

  it('keeps three decimals for weight', () => {
    // Grams matter when a monthly target is expressed in KG.
    expect(toNumber(weight(1.2345))).toBe(1.235);
    expect(toNumber(weight(0.0004))).toBe(0);
  });

  it('treats null, undefined and empty string as zero', () => {
    expect(toNumber(dec(null))).toBe(0);
    expect(toNumber(dec(undefined))).toBe(0);
    expect(toNumber(dec(''))).toBe(0);
  });

  it('returns zero rather than Infinity when dividing by zero', () => {
    // A NaN or Infinity here would propagate silently into an invoice total.
    expect(toNumber(div(100, 0))).toBe(0);
  });

  it('computes a percentage of an amount', () => {
    expect(toNumber(percentOf(250, 18))).toBe(45);
  });

  it('returns 0% rather than NaN when the base is zero', () => {
    expect(percentage(50, 0)).toBe(0);
    expect(percentage(0, 0)).toBe(0);
  });

  it('computes achievement percentage', () => {
    expect(percentage(6500, 13000)).toBe(50);
    expect(percentage(13000, 13000)).toBe(100);
    expect(percentage(14300, 13000)).toBe(110);
  });

  it('subtracts negatives correctly', () => {
    expect(toNumber(sub(100, -50))).toBe(150);
  });
});

describe('invoice round-off', () => {
  it('rounds to the nearest rupee and reports the difference', () => {
    const up = roundOff(1234.56);
    expect(toNumber(up.rounded)).toBe(1235);
    expect(toNumber(up.difference)).toBe(0.44);

    const down = roundOff(1234.4);
    expect(toNumber(down.rounded)).toBe(1234);
    expect(toNumber(down.difference)).toBe(-0.4);
  });

  it('reports no difference on an exact rupee', () => {
    const result = roundOff(500);
    expect(toNumber(result.rounded)).toBe(500);
    expect(toNumber(result.difference)).toBe(0);
  });

  it('always reconstructs the original from rounded minus difference', () => {
    for (const amount of [10.01, 99.99, 0.5, 1500.499, 7.005]) {
      const { rounded, difference } = roundOff(amount);
      expect(toNumber(money(sub(rounded, difference)))).toBe(toNumber(money(amount)));
    }
  });
});
