import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';
import { StatCard } from '@/components/ui';

/**
 * Vehicle Planning Phase 7G3C — StatCard's default-vs-opt-in wrapping
 * contract.
 *
 * Narrow and direct on purpose: StatCard has 13 other active callers
 * (DashboardPage, ReportsPage, VehiclePlanSummaryPage, etc.) that must see
 * byte-identical behaviour when wrapLabel/wrapValue are omitted — this file
 * exists to prove that contract in isolation, independent of any one page's
 * own fixtures/mocks, not to become a general UI test suite.
 */

describe('StatCard — default behaviour (wrapLabel/wrapValue omitted)', () => {
  it('1. label truncates by default', () => {
    render(<StatCard label="Total Outstanding" value="₹1,111.11" />);
    const label = screen.getByText('Total Outstanding');
    expect(label.className).toContain('truncate');
    expect(label.className).not.toContain('break-words');
    expect(label.className).not.toContain('whitespace-normal');
  });

  it('2. value truncates at 27px by default', () => {
    render(<StatCard label="Total Outstanding" value="₹1,111.11" />);
    const value = screen.getByText('₹1,111.11');
    expect(value.className).toContain('truncate');
    expect(value.className).toContain('text-[27px]');
    expect(value.className).not.toContain('break-words');
  });

  it('3. hint is unaffected — still truncates, out of 7G3C scope', () => {
    render(<StatCard label="Fully Paid" value="12" hint="orders" />);
    const hint = screen.getByText('orders');
    expect(hint.className).toContain('truncate');
  });
});

describe('StatCard — wrapLabel opt-in', () => {
  it('4. wrapLabel=true wraps the label, no truncate', () => {
    render(<StatCard label="Total Outstanding" value="₹1,111.11" wrapLabel />);
    const label = screen.getByText('Total Outstanding');
    expect(label.className).toContain('whitespace-normal');
    expect(label.className).toContain('break-words');
    expect(label.className).not.toContain('truncate');
  });
});

describe('StatCard — wrapValue opt-in', () => {
  it('5. wrapValue=true wraps the value with the scoped responsive font steps, no truncate', () => {
    render(<StatCard label="Total Outstanding" value="₹15,03,682.43" wrapValue />);
    const value = screen.getByText('₹15,03,682.43');
    expect(value.className).toContain('whitespace-normal');
    expect(value.className).toContain('break-words');
    expect(value.className).toContain('text-[22px]');
    expect(value.className).toContain('sm:text-[24px]');
    expect(value.className).toContain('2xl:text-[27px]');
    expect(value.className).not.toContain('truncate');
    expect(value.className).not.toContain('text-[27px] ');
  });
});

describe('StatCard — wrapLabel and wrapValue are independent', () => {
  it('6. wrapLabel alone: label wraps, value still truncates', () => {
    render(<StatCard label="Total Outstanding" value="₹1,111.11" wrapLabel />);
    const label = screen.getByText('Total Outstanding');
    const value = screen.getByText('₹1,111.11');
    expect(label.className).toContain('break-words');
    expect(value.className).toContain('truncate');
    expect(value.className).not.toContain('break-words');
  });

  it('7. wrapValue alone: value wraps, label still truncates', () => {
    render(<StatCard label="Total Outstanding" value="₹1,111.11" wrapValue />);
    const label = screen.getByText('Total Outstanding');
    const value = screen.getByText('₹1,111.11');
    expect(value.className).toContain('break-words');
    expect(label.className).toContain('truncate');
    expect(label.className).not.toContain('break-words');
  });
});
