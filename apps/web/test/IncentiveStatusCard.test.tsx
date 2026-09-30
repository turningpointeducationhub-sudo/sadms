import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import * as React from 'react';
import { MemoryRouter } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const apiGet = vi.fn();
vi.mock('@/lib/api', () => ({ apiGet: (...args: unknown[]) => apiGet(...args) }));

const { IncentiveStatusCard } = await import('@/components/IncentiveStatusCard');

/**
 * The dashboard incentive card.
 *
 * The card's whole reason to exist is the *unearned* row — a scheme still
 * short of its bar pays nothing, so it is absent from the payout screen, and
 * the shortfall is the one number that can still change behaviour before the
 * month closes. These tests pin that it is asked for and rendered.
 */
describe('IncentiveStatusCard', () => {
  const threshold = (over: Record<string, unknown> = {}) => ({
    ruleId: 'r1',
    ruleName: 'Monthly 13,000 KG achievement',
    basis: 'THRESHOLD',
    scopeLabel: 'All products',
    rate: 15_000,
    threshold: 13_000,
    qualifyingPeriods: 0,
    periodsWithSales: 1,
    longestStreak: null,
    qualifyingPeriodKeys: [],
    bestPeriodValue: 12_249,
    shortfall: 751,
    earned: false,
    amount: 0,
    capped: false,
    ...over,
  });

  const payload = (contributions: Array<Record<string, unknown>>) => ({
    executives: [{
      salesExecutiveId: 'e1',
      name: 'Priya Nair',
      employeeCode: 'EMP002',
      totalWeightKg: 12_249,
      totalIncentive: contributions.reduce((sum, row) => sum + (row.amount as number), 0),
      contributions,
    }],
    totals: { incentive: contributions.reduce((sum, row) => sum + (row.amount as number), 0), weightKg: 12_249 },
  });

  function setup(isExecutive: boolean) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });

    return render(
      <QueryClientProvider client={client}>
        <MemoryRouter>
          <IncentiveStatusCard isExecutive={isExecutive} />
        </MemoryRouter>
      </QueryClientProvider>,
    );
  }

  beforeEach(() => {
    apiGet.mockReset();
  });

  it('asks for unearned schemes, which the payout screen omits', async () => {
    apiGet.mockResolvedValue(payload([threshold()]));
    setup(true);

    await screen.findByText('Monthly 13,000 KG achievement');

    expect(apiGet).toHaveBeenCalledWith(
      '/incentives/calculate',
      expect.objectContaining({ includeUnearned: true }),
    );
  });

  it('shows how far short a scheme still is', async () => {
    apiGet.mockResolvedValue(payload([threshold()]));
    setup(true);

    // The actionable sentence: 751 KG stands between this rep and ₹15,000.
    expect(await screen.findByText(/751 KG to go/)).toBeInTheDocument();
    expect(screen.getByText(/12,249 of 13,000 KG/)).toBeInTheDocument();
  });

  it('reports qualifying days and the run length once a daily scheme has paid', async () => {
    apiGet.mockResolvedValue(payload([
      threshold({
        ruleId: 'r2',
        ruleName: 'Daily 500 KG achievement',
        rate: 500,
        threshold: 500,
        qualifyingPeriods: 4,
        longestStreak: 4,
        qualifyingPeriodKeys: ['2026-06-01', '2026-06-02', '2026-06-03', '2026-06-04'],
        bestPeriodValue: 620,
        shortfall: 0,
        earned: true,
        amount: 2_000,
      }),
    ]));
    setup(true);

    expect(await screen.findByText(/4 days/)).toBeInTheDocument();
    expect(screen.getByText(/best run 4 in a row/)).toBeInTheDocument();
  });

  it('says "1 day", not "1 days"', async () => {
    apiGet.mockResolvedValue(payload([
      threshold({
        ruleName: 'Daily 500 KG achievement',
        rate: 500, threshold: 500, qualifyingPeriods: 1, longestStreak: 1,
        earned: true, amount: 500, shortfall: 0,
      }),
    ]));
    setup(true);

    expect(await screen.findByText(/\b1 day\b/)).toBeInTheDocument();
  });

  it('refetches for the previous month when the toggle is used', async () => {
    apiGet.mockResolvedValue(payload([threshold()]));
    setup(true);

    await screen.findByText('Monthly 13,000 KG achievement');

    const now = new Date();
    const previous = new Date(now.getFullYear(), now.getMonth() - 1, 1);
    const expectedFrom = `${previous.getFullYear()}-${String(previous.getMonth() + 1).padStart(2, '0')}-01`;

    await userEvent.click(screen.getByRole('button', { name: 'Last month' }));

    expect(apiGet).toHaveBeenLastCalledWith(
      '/incentives/calculate',
      expect.objectContaining({ from: expectedFrom }),
    );
  });

  it('shows the admin the wage bill and how many executives are earning', async () => {
    apiGet.mockResolvedValue(payload([
      threshold({ earned: true, amount: 15_000, shortfall: 0, qualifyingPeriods: 1 }),
    ]));
    setup(false);

    expect(await screen.findByText('Payable so far')).toBeInTheDocument();
    expect(screen.getByText('Executives earning')).toBeInTheDocument();
    expect(screen.getByText('Priya Nair')).toBeInTheDocument();
  });

  it('tells the admin the nearest miss, which is the winnable payout', async () => {
    apiGet.mockResolvedValue(payload([threshold()]));
    setup(false);

    // Nobody earning yet, but 751 KG is still recoverable before month end.
    expect(await screen.findByText(/751 KG to/)).toBeInTheDocument();
  });
});
