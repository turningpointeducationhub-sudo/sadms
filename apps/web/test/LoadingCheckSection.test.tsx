import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import * as React from 'react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import type { LoadingState } from '@/types/tripLoading';

/** P28d — loading check dialog and helpers (rules are the server's; these only prove what the screen says and sends). */

const apiGet = vi.fn();
const apiPost = vi.fn();
vi.mock('@/lib/api', async () => {
  const actual = await vi.importActual<typeof import('@/lib/api')>('@/lib/api');
  return { ...actual, apiGet: (...a: unknown[]) => apiGet(...a), apiPost: (...a: unknown[]) => apiPost(...a) };
});
vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn(), warning: vi.fn() } }));
const { ageText, checkBadge, loadedError, LoadingCheckDialog } = await import('@/components/vehiclePlans/LoadingCheckSection');

const state = (o: Partial<LoadingState> = {}): LoadingState => ({
  planId: 'p1', planNumber: 'VP/TEST/0042', planStatus: 'PLANNED', contentVersion: 5, gate: { live: true, goLiveAt: 'x' }, bypass: null,
  canRecordCheck: true, goneOrders: [], activeCheck: null, dispatchable: false, dispatchRequiresCheck: true, dispatchBlockedReason: null, history: [],
  evidence: { evidence: 'NOT_DISPATCHED', label: '' }, replayed: false,
  lines: [
    { vehiclePlanOrderItemId: 'a', orderId: 'o1', orderNumber: 'SO/TEST/0101', retailerName: 'Demo Kirana', productName: 'Fictional Rice', sku: null, unit: 'KG', unitDecimals: 3, plannedQty: 10 },
    { vehiclePlanOrderItemId: 'b', orderId: 'o2', orderNumber: 'SO/TEST/0102', retailerName: 'Sample Stores', productName: 'Fictional Atta', sku: null, unit: 'BAG', unitDecimals: 0, plannedQty: 3 },
  ],
  ...o,
});

function renderDialog(s = state()) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(<QueryClientProvider client={client}><LoadingCheckDialog planId="p1" state={s} open onOpenChange={() => {}} /></QueryClientProvider>);
}

describe('P28d loading check helpers', () => {
  it('ageText', () => {
    const now = new Date('2026-10-22T10:00:00Z');
    expect(ageText('2026-10-22 09:59:40.000', now)).toBe('just now');
    expect(ageText('2026-10-22 09:45:00.000', now)).toBe('15 min ago');
    expect(ageText('2026-10-22 06:55:00.000', now)).toBe('3 h 5 min ago');
    expect(ageText('2026-10-19 10:00:00.000', now)).toBe('3 days ago');
  });
  it('loadedError: whole BAG units, KG decimals, never more than planned, required', () => {
    const [kg, bag] = state().lines;
    expect(loadedError('10', kg)).toBeNull();
    expect(loadedError('9.995', kg)).toBeNull();
    expect(loadedError('9.9951', kg)).toMatch(/at most 3 decimal/);
    expect(loadedError('2.5', bag)).toMatch(/whole units only/);
    expect(loadedError('4', bag)).toMatch(/More than planned/);
    expect(loadedError('', bag)).toMatch(/Enter what was loaded/);
    expect(loadedError('-1', bag)).toMatch(/Enter a number/);
  });
  it('checkBadge never calls a check that no longer applies "matched"', () => {
    const base = { id: 'c', checkNo: 2, label: 'LC-2', checkedAt: '', checkedByName: null, note: null, planContentVersion: 5, active: true,
      supersededAt: null, supersededReason: null, supersededText: null, usedForDispatchAt: null, shortLines: [], lineCount: 2, reasons: [] };
    expect(checkBadge(state()).label).toBe('Loading not checked');
    const old = { ...base, active: false, result: 'MATCHED', applies: false, supersededReason: 'PLAN_REOPENED', supersededText: 'the plan was reopened to Draft' };
    expect(checkBadge(state({ history: [old] })).label).toBe('No current valid check');
    expect(checkBadge(state({ activeCheck: { ...base, result: 'MATCHED', applies: true } })).label).toBe('Loading matched · LC-2');
    expect(checkBadge(state({ activeCheck: { ...base, result: 'MATCHED', applies: false } })).label).toBe('LC-2 out of date — recheck required');
    expect(checkBadge(state({ activeCheck: { ...base, result: 'SHORT', applies: false } })).label).toBe('Short · LC-2');
  });
});

describe('P28d Confirm loaded quantities dialog', () => {
  beforeEach(() => { apiGet.mockReset(); apiPost.mockReset(); });

  it('a short line is flagged, the dialog explains dispatch stays blocked, and the count is sent with the plan version and a retry key', async () => {
    apiPost.mockResolvedValue(state({ activeCheck: { id: 'lc1', checkNo: 1, label: 'LC-1', result: 'SHORT', checkedAt: '', checkedByName: null, note: null, planContentVersion: 5,
      active: true, supersededAt: null, supersededReason: null, supersededText: null, usedForDispatchAt: null, shortLines: [], lineCount: 2, applies: false, reasons: [] } }));
    renderDialog();
    const u = userEvent.setup();
    await u.type(screen.getByLabelText(/Loaded quantity for Fictional Rice/), '10');
    await u.type(screen.getByLabelText(/Loaded quantity for Fictional Atta/), '2');
    expect(screen.getByText('Short by 1 BAG')).toBeInTheDocument();
    expect(screen.getByText(/1 line\(s\) short\./)).toBeInTheDocument();
    expect(screen.getByText(/cannot be dispatched with it/)).toBeInTheDocument();
    expect(screen.getByText(/does not change\s+stock, orders, invoices or payments/)).toBeInTheDocument();
    await u.click(screen.getByRole('button', { name: /record loading check/i }));
    expect(apiPost).toHaveBeenCalledWith('/vehicle-plans/p1/loading-checks', expect.objectContaining({
      basedOnContentVersion: 5, idempotencyKey: expect.stringMatching(/^[0-9a-f-]{36}$/),
      lines: [{ vehiclePlanOrderItemId: 'a', loadedQty: '10' }, { vehiclePlanOrderItemId: 'b', loadedQty: '2' }],
    }));
  });

  it('more than planned or a fractional BAG blocks the submit (the server refuses it as well)', async () => {
    renderDialog();
    const u = userEvent.setup();
    await u.type(screen.getByLabelText(/Loaded quantity for Fictional Rice/), '11');
    await u.type(screen.getByLabelText(/Loaded quantity for Fictional Atta/), '2.5');
    expect(screen.getByText(/More than planned/)).toBeInTheDocument();
    expect(screen.getByText(/whole units only/)).toBeInTheDocument();
    expect(screen.getByRole('button', { name: /record loading check/i })).toBeDisabled();
  });

  it('every line at plan: "✓ matches" on each, no short notice', async () => {
    renderDialog();
    const u = userEvent.setup();
    await u.type(screen.getByLabelText(/Loaded quantity for Fictional Rice/), '10');
    await u.type(screen.getByLabelText(/Loaded quantity for Fictional Atta/), '3');
    expect(screen.getAllByText('✓ matches')).toHaveLength(2);
    expect(screen.queryByText(/short\./)).toBeNull();
    expect(within(screen.getByRole('dialog')).getByRole('button', { name: /record loading check/i })).toBeEnabled();
  });
});
