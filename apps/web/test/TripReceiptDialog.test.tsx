import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import * as React from 'react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import type { TripStockReconciliation } from '@/types/tripStockReconciliation';

/** P28b — Trip Stock Reconciliation → Record Receipt (count → review → Verify & Approve). */

const apiGet = vi.fn();
const apiPost = vi.fn();
vi.mock('@/lib/api', async () => {
  const actual = await vi.importActual<typeof import('@/lib/api')>('@/lib/api');

  return { ...actual, apiGet: (...a: unknown[]) => apiGet(...a), apiPost: (...a: unknown[]) => apiPost(...a) };
});
vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() } }));

const { TripReceiptDialog, lineError } = await import('@/components/vehiclePlans/TripReceiptDialog');

const base = {
  orderItemId: 'oi', productId: 'p', sku: 'S', bagSizeKg: null, orderedQty: 10, plannedSource: 'TRIP_SNAPSHOT' as const, plannedWeightKg: 10,
  deliveredQty: 0, notAcceptedQty: 0, restockedQty: 0, damagedQty: 0, writtenOffQty: 0, legacyResolvedQty: 0, notAttemptedQty: 0,
  state: 'AWAITING_RETURN' as const, outstanding: true, notAttemptedRecorded: true,
};

function trip(): TripStockReconciliation {
  return {
    plan: { id: 'vp1', planNumber: 'VP/2026-27/00042', planDate: '2026-10-13', status: 'COMPLETED', vehicleRegistrationNumber: 'MH12', vehicleType: null,
      driverName: 'Ravi', driverPhone: '9', godownName: 'Main', godownCode: 'G1', dispatchedAt: null, completedAt: null, completedByName: null,
      completionNotes: null, godownId: 'g1', returnsRecorded: true },
    receiptsAllowed: true,
    loading: { evidence: 'NOT_RECORDED', label: 'Planned quantities only — physical loading is not recorded' },
    tripState: 'OUTSTANDING',
    counts: { lines: 2, linesOutstanding: 2, awaitingReturnLines: 2, notAttemptedLines: 0, inconsistentLines: 0 },
    products: [],
    orders: [
      { orderId: 'o1', orderNumber: 'SO/1', orderStatus: 'DISPATCHED', retailerName: 'Shop Gamma', retailerCode: 'R3', stopSequence: 3,
        releasedForReplanAt: null, cancelledAfterDispatch: false, attempts: [],
        lines: [{ ...base, orderItemId: 'a', productName: 'Atta 25 KG', unit: 'BAG', unitDecimals: 0, plannedQty: 4, expectedNotAttemptedQty: 4, pendingReturnQty: 4,
          receivableSources: [{ sourceType: 'EXPECTATION', sourceId: 'tre-1', pendingQty: 4, label: 'Never attempted — recorded at trip completion', occurredAt: '2026-10-13 14:10:00.000' }] }] },
      { orderId: 'o2', orderNumber: 'SO/2', orderStatus: 'OUT_FOR_DELIVERY', retailerName: 'Shop Alpha', retailerCode: 'R1', stopSequence: 1,
        releasedForReplanAt: null, cancelledAfterDispatch: false, attempts: [],
        lines: [{ ...base, orderItemId: 'b', productName: 'Rice', unit: 'KG', unitDecimals: 3, plannedQty: 10, deliveredQty: 5, notAcceptedQty: 5, expectedNotAttemptedQty: 0,
          notAttemptedRecorded: false, pendingReturnQty: 5,
          receivableSources: [{ sourceType: 'ATTEMPT_LINE', sourceId: 'dei-1', pendingQty: 5, label: 'Not accepted — Partial Delivery', occurredAt: '2026-10-13 05:30:00.000' }] }] },
    ],
    returns: [], unitRuleExceptions: [], readOnly: true,
  };
}

function setup(onOpenChange = vi.fn()) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  render(<QueryClientProvider client={client}><TripReceiptDialog data={trip()} open onOpenChange={onOpenChange} /></QueryClientProvider>);

  return onOpenChange;
}

describe('TripReceiptDialog (P28b)', () => {
  beforeEach(() => {
    apiGet.mockReset(); apiPost.mockReset();
    apiGet.mockResolvedValue([{ id: 'g1', code: 'G1', name: 'Main Godown', address: null, latitude: null, longitude: null },
      { id: 'g2', code: 'G2', name: 'Second', address: null, latitude: null, longitude: null }]);
  });

  it('lists every receivable source, godown defaulted to the trip godown', async () => {
    setup();
    expect(await screen.findByText('Never attempted — recorded at trip completion')).toBeInTheDocument();
    expect(screen.getByText('Not accepted — Partial Delivery')).toBeInTheDocument();
    expect(await screen.findByRole('option', { name: 'Main Godown (G1)' })).toBeInTheDocument();
    expect((screen.getByLabelText(/receiving godown/i) as HTMLSelectElement).value).toBe('g1');
  });

  it('refuses a fractional BAG and more than is pending; Review stays disabled', async () => {
    const user = userEvent.setup();
    setup();
    const sal = await screen.findByLabelText(/saleable quantity for atta 25 kg/i);
    await user.type(sal, '1.5');
    expect(screen.getByText('BAG: whole numbers only')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Review' })).toBeDisabled();
    await user.clear(sal);
    await user.type(sal, '3');
    await user.type(screen.getByLabelText(/damaged quantity for atta 25 kg/i), '2');
    expect(screen.getByText(/are not back/)).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Review' })).toBeDisabled();
  });

  it('review shows the stock effect before anything is saved; approve posts once with both sources', async () => {
    const user = userEvent.setup();
    apiPost.mockResolvedValue({});
    const onOpenChange = setup();
    await user.type(await screen.findByLabelText(/saleable quantity for atta 25 kg/i), '3');
    await user.type(screen.getByLabelText(/damaged quantity for atta 25 kg/i), '1');
    await user.type(screen.getByLabelText(/saleable quantity for rice/i), '4.5');
    await user.click(screen.getByRole('button', { name: 'Review' }));
    expect(apiPost).not.toHaveBeenCalled();
    expect(screen.getByText(/Stock effect on approval:/).parentElement?.textContent).toMatch(/Atta 25 KG \+3 BAG, Rice \+4\.5/);
    await user.click(screen.getByRole('button', { name: /verify & approve/i }));
    await new Promise((r) => setTimeout(r, 0));
    expect(apiPost).toHaveBeenCalledTimes(1);
    const [url, body] = apiPost.mock.calls[0];
    expect(url).toBe('/vehicle-plans/vp1/stock-reconciliation/receipts');
    expect(body.receivingGodownId).toBe('g1');
    expect(body.lines).toEqual([
      { sourceType: 'EXPECTATION', sourceId: 'tre-1', saleableQty: '3', damagedQty: '1' },
      { sourceType: 'ATTEMPT_LINE', sourceId: 'dei-1', saleableQty: '4.5', damagedQty: '0' },
    ]);
    expect(typeof body.idempotencyKey).toBe('string');
    expect(onOpenChange).toHaveBeenCalledWith(false);
  });

  it('a damaged-only receipt says saleable stock is unchanged', async () => {
    const user = userEvent.setup();
    setup();
    await user.type(await screen.findByLabelText(/damaged quantity for atta 25 kg/i), '2');
    await user.click(screen.getByRole('button', { name: 'Review' }));
    expect(screen.getByText(/Stock effect on approval:/).parentElement?.textContent).toMatch(/none \(damaged goods only\)/);
  });
});

/** Owner rule 2026-10-17 — fractional expected-back rows; same rule as DeliveryReturnService (backend test section P). */
describe('TripReceiptDialog — exact fractional remainder (P28b precision rule)', () => {
  const src = (pendingQty: number) => ({ sourceType: 'EXPECTATION' as const, sourceId: 'tre-x', pendingQty, label: 'Never attempted', occurredAt: '2026-10-17 10:00:00.000' });
  const bag = (pendingQty: number) => ({ source: src(pendingQty), unit: 'BAG', unitDecimals: 0 });
  const kg2 = (pendingQty: number) => ({ source: src(pendingQty), unit: 'KG', unitDecimals: 2 });

  it('fractional BAG row: the exact remainder is accepted in either box, alone or after whole bags', () => {
    expect(lineError('2.5', '', bag(2.5))).toBeNull();
    expect(lineError('', '2.5', bag(2.5))).toBeNull();
    expect(lineError('2', '0.5', bag(2.5))).toBeNull();
    expect(lineError('0.5', '2', bag(2.5))).toBeNull();
    expect(lineError('2', '', bag(2.5))).toBeNull(); // a whole-unit receipt first
    expect(lineError('0.5', '', bag(0.5))).toBeNull(); // then the exact fractional remainder
  });

  it('fractional KG row with KG configured to 2 decimals: 1.125 resolvable exactly, 0.125 alone refused', () => {
    expect(lineError('1.125', '', kg2(1.125))).toBeNull();
    expect(lineError('1', '0.125', kg2(1.125))).toBeNull();
    expect(lineError('0.125', '', kg2(1.125))).toBe('KG: at most 2 decimals');
    expect(lineError('1.12', '', kg2(1.125))).toBeNull(); // valid at 2 decimals, leaves 0.005 pending
    expect(lineError('0.005', '', kg2(0.005))).toBeNull();
  });

  it('refuses a non-exact invalid fraction, two fractional boxes, and over-receipts', () => {
    expect(lineError('0.5', '', bag(2.5))).toBe('BAG: whole numbers only');
    expect(lineError('1.5', '', bag(2.5))).toBe('BAG: whole numbers only');
    expect(lineError('0.5', '0.5', bag(1.5))).toBe('BAG: whole numbers only');
    expect(lineError('0.7', '0.8', bag(1.5))).toBe('BAG: whole numbers only');
    expect(lineError('3', '', bag(2.5))).toBe('Only 2.500 BAG are not back');
    expect(lineError('2.5', '0.5', bag(2.5))).toBe('BAG: whole numbers only');
    expect(lineError('1.13', '', kg2(1.125))).toBe('Only 1.125 KG are not back');
  });

  it('a clean row never takes the exception, whatever other rows show', () => {
    expect(lineError('0.5', '', bag(2))).toBe('BAG: whole numbers only');
    expect(lineError('1', '0.5', bag(2))).toBe('BAG: whole numbers only');
    expect(lineError('0.125', '', kg2(3))).toBe('KG: at most 2 decimals');
  });

  it('in the dialog: a clean row is refused while the fractional row of the same product accepts its exact remainder', async () => {
    const user = userEvent.setup();
    const data = trip();
    const line = data.orders[0].lines[0];
    data.orders[0].lines[0] = { ...line, pendingReturnQty: 2.5, receivableSources: [{ ...line.receivableSources![0], pendingQty: 2.5 }] };
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    data.orders.push({ ...data.orders[0], orderId: 'o3', orderNumber: 'SO/3', retailerName: 'Shop Clean',
      lines: [{ ...line, orderItemId: 'c', receivableSources: [{ ...line.receivableSources![0], sourceId: 'tre-clean', pendingQty: 4 }] }] });
    render(<QueryClientProvider client={client}><TripReceiptDialog data={data} open onOpenChange={vi.fn()} /></QueryClientProvider>);
    const [fracSal, cleanSal] = await screen.findAllByLabelText(/saleable quantity for atta 25 kg/i);
    const [fracDam] = screen.getAllByLabelText(/damaged quantity for atta 25 kg/i);
    await user.type(cleanSal, '0.5');
    expect(screen.getByText('BAG: whole numbers only')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Review' })).toBeDisabled();
    await user.clear(cleanSal);
    await user.type(fracSal, '2');
    await user.type(fracDam, '0.5');
    expect(screen.queryByText(/whole numbers only|are not back/)).toBeNull();
    expect(screen.getByRole('button', { name: 'Review' })).toBeEnabled();
  });
});
