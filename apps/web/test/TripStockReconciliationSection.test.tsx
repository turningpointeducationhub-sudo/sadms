import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import * as React from 'react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import type { TripStockReconciliation } from '@/types/tripStockReconciliation';

/** P28a — read-only Trip Stock Reconciliation section on the vehicle plan page. */

const apiGet = vi.fn();
const apiPost = vi.fn();
vi.mock('@/lib/api', async () => {
  const actual = await vi.importActual<typeof import('@/lib/api')>('@/lib/api');

  return { ...actual, apiGet: (...args: unknown[]) => apiGet(...args), apiPost: (...args: unknown[]) => apiPost(...args) };
});
vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() } }));

const { TripStockReconciliationSection, distinctSku, formatUtcAsIst, loadingNote, productStatus, RESOLVED_MEANING } = await import('@/components/vehiclePlans/TripStockReconciliationSection');

function setup() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });

  return render(
    <QueryClientProvider client={client}>
      <TripStockReconciliationSection planId="vp1" />
    </QueryClientProvider>,
  );
}

const line = (o: Partial<TripStockReconciliation['orders'][number]['lines'][number]>) => ({
  orderItemId: 'oi1', productId: 'rice', productName: 'Rice', sku: 'R-1', unit: 'KG', unitDecimals: 3, bagSizeKg: null,
  orderedQty: 10, plannedQty: 10, plannedSource: 'TRIP_SNAPSHOT' as const, plannedWeightKg: 10, deliveredQty: 5, notAcceptedQty: 5,
  restockedQty: 4, writtenOffQty: 0, legacyResolvedQty: 0, pendingReturnQty: 1, notAttemptedQty: 0, state: 'AWAITING_RETURN' as const,
  outstanding: true, ...o,
});

function fixture(): TripStockReconciliation {
  return {
    plan: {
      id: 'vp1', planNumber: 'VP/2026-27/00042', planDate: '2026-10-13', status: 'COMPLETED', vehicleRegistrationNumber: 'MH12FX4821',
      vehicleType: null, driverName: 'Ravi Demo', driverPhone: '9000000001', godownName: 'Main Godown', godownCode: 'G1',
      dispatchedAt: '2026-10-13 02:50:00.000', completedAt: '2026-10-13 14:10:00.000', completedByName: 'Admin', completionNotes: null,
    },
    loading: { evidence: 'NOT_RECORDED', label: 'Planned quantities only — physical loading is not recorded' },
    tripState: 'OUTSTANDING',
    counts: { lines: 3, linesOutstanding: 2, awaitingReturnLines: 1, notAttemptedLines: 1, inconsistentLines: 0 },
    products: [
      { productId: 'atta', productName: 'Atta 25 KG', sku: 'A-25', unit: 'BAG', unitDecimals: 0, plannedQty: 4, plannedWeightKg: 100,
        deliveredQty: 0, notAcceptedQty: 0, restockedQty: 0, writtenOffQty: 0, legacyResolvedQty: 0, pendingReturnQty: 0, notAttemptedQty: 4,
        cancelledOrderQty: 0, orderCount: 1, outstandingLines: 1 },
      { productId: 'rice', productName: 'Rice', sku: 'R-1', unit: 'KG', unitDecimals: 3, plannedQty: 18, plannedWeightKg: 18,
        deliveredQty: 13, notAcceptedQty: 5, restockedQty: 4, writtenOffQty: 0, legacyResolvedQty: 0, pendingReturnQty: 1, notAttemptedQty: 0,
        cancelledOrderQty: 0, orderCount: 2, outstandingLines: 1 },
    ],
    orders: [
      { orderId: 'o1', orderNumber: 'SO/1', orderStatus: 'OUT_FOR_DELIVERY', retailerName: 'Shop Alpha', retailerCode: 'R1', stopSequence: 1,
        releasedForReplanAt: null, cancelledAfterDispatch: false, lines: [line({})],
        attempts: [{ eventId: 'e1', eventType: 'DELIVERED', outcome: 'PARTIAL', reason: 'CUSTOMER_REFUSED', notes: null, recipientName: null,
          occurredAt: '2026-10-13 05:32:00.000', driverName: 'Ravi Demo', driverCode: 'D7',
          lines: [{ deliveryEventItemId: 'd1', orderItemId: 'oi1', productName: 'Rice', unit: 'KG', deliveredQty: 5, notAcceptedQty: 5, reason: 'Customer refused', pendingReturnQty: 1 }] }] },
      { orderId: 'o2', orderNumber: 'SO/2', orderStatus: 'DELIVERED', retailerName: 'Shop Delta', retailerCode: 'R4', stopSequence: 4,
        releasedForReplanAt: null, cancelledAfterDispatch: false,
        lines: [line({ orderItemId: 'oi2', plannedQty: 8, plannedWeightKg: 8, deliveredQty: 8, notAcceptedQty: 0, restockedQty: 0, pendingReturnQty: 0, state: 'DELIVERED', outstanding: false })],
        attempts: [] },
      { orderId: 'o3', orderNumber: 'SO/3', orderStatus: 'DISPATCHED', retailerName: 'Shop Gamma', retailerCode: 'R3', stopSequence: 3,
        releasedForReplanAt: null, cancelledAfterDispatch: false,
        lines: [line({ orderItemId: 'oi3', productId: 'atta', productName: 'Atta 25 KG', unit: 'BAG', unitDecimals: 0, plannedQty: 4, plannedWeightKg: 100,
          deliveredQty: 0, notAcceptedQty: 0, restockedQty: 0, pendingReturnQty: 0, notAttemptedQty: 4, state: 'NOT_ATTEMPTED' })],
        attempts: [] },
    ],
    returns: [{ id: 'r1', deliveryEventItemId: 'd1', orderId: 'o1', orderNumber: 'SO/1', orderItemId: 'oi1', productName: 'Rice', unit: 'KG',
      returnedQty: 4, disposition: 'RESTOCK', reason: '4 KG counted', receivedByUserName: 'Admin', createdAt: '2026-10-14 04:00:00.000',
      reversedAt: null, stockMovementId: 'm1', breaksWholeUnitRule: false }],
    unitRuleExceptions: [],
    readOnly: true,
  };
}

describe('TripStockReconciliationSection (P28a)', () => {
  beforeEach(() => { apiGet.mockReset(); apiPost.mockReset(); });

  it('loads the trip read model from the new endpoint and never posts anything', async () => {
    apiGet.mockResolvedValue(fixture());
    setup();
    expect(await screen.findByText('Outstanding quantities')).toBeInTheDocument();
    expect(apiGet).toHaveBeenCalledWith('/vehicle-plans/vp1/stock-reconciliation');
    expect(apiPost).not.toHaveBeenCalled();
  });

  it('labels quantities as planned (loading not recorded) and "not attempted" as a calculation', async () => {
    apiGet.mockResolvedValue(fixture());
    setup();
    expect(await screen.findByText(/physical loading is not recorded/)).toBeInTheDocument();
    // P28b wording: recorded at completion; a calculation only on trips without a return record.
    expect(screen.getByText(/is recorded when the trip is completed/)).toBeInTheDocument();
    // Column headers say Planned; there is no Loaded / Confirmed column in this version.
    expect(screen.getAllByText('Planned').length).toBeGreaterThan(0);
    expect(screen.queryByRole('columnheader', { name: /loaded|confirmed/i })).toBeNull();
  });

  it('keeps BAG and KG as separate rows, each with its unit, and has no total row', async () => {
    apiGet.mockResolvedValue(fixture());
    const { container } = setup();
    await screen.findByText('Outstanding quantities');
    const desktop = container.querySelector('table') as HTMLTableElement;
    const rows = within(desktop).getAllByRole('row');
    expect(rows).toHaveLength(3); // header + 2 product rows
    expect(within(rows[1]).getAllByText('BAG').length).toBeGreaterThan(0);
    expect(within(rows[2]).getAllByText('KG').length).toBeGreaterThan(0);
    expect(within(desktop).queryByText(/^total$/i)).toBeNull();
  });

  it('drills down from a product to its orders and delivery attempts', async () => {
    const user = userEvent.setup();
    apiGet.mockResolvedValue(fixture());
    const { container } = setup();
    await screen.findByText('Outstanding quantities');
    const desktop = container.querySelector('table') as HTMLTableElement;
    await user.click(within(desktop).getByText('Rice'));
    expect(within(desktop).getByText('SO/1')).toBeInTheDocument();
    expect(within(desktop).getByText('SO/2')).toBeInTheDocument();
    expect(within(desktop).getByText('Partial Delivery')).toBeInTheDocument();
    // the column header (P28c), the product row and the SO/1 line (product rows use their lines' words since P28b1)
    expect(within(desktop).getAllByText('Awaiting return')).toHaveLength(3);
  });

  it('shows an unattempted stop as "Not attempted" with no invented attempt', async () => {
    const user = userEvent.setup();
    apiGet.mockResolvedValue(fixture());
    const { container } = setup();
    await screen.findByText('Outstanding quantities');
    const desktop = container.querySelector('table') as HTMLTableElement;
    await user.click(within(desktop).getByText('Atta 25 KG'));
    // the column header, the product row's badge and the line's badge
    expect(within(desktop).getAllByText('Not attempted')).toHaveLength(3);
    expect(within(desktop).getByText('No delivery attempt recorded on this trip.')).toBeInTheDocument();
  });

  it('P28b — the phone card counts goods recorded at completion as not attempted, like the desktop column', async () => {
    const user = userEvent.setup();
    const data = fixture();
    const gamma = data.orders[2].lines[0];
    data.orders[2].lines[0] = { ...gamma, notAttemptedQty: 0, expectedNotAttemptedQty: 4, pendingReturnQty: 4, state: 'AWAITING_RETURN' };
    apiGet.mockResolvedValue(data);
    setup();
    await screen.findByText('Outstanding quantities');
    await user.click(screen.getByRole('button', { name: 'Show orders (1)' }));
    expect(screen.getByText(/not attempted 4 BAG\s*\(recorded at completion\)/)).toBeInTheDocument();
  });

  it('P28b recovery mode — shows the pause message and no Record Receipt; the report stays available', async () => {
    const data = fixture();
    apiGet.mockResolvedValue({ ...data, receiptsAllowed: false, receiptsPausedMessage: 'Receiving goods is paused while trip stock reconciliation is checked.' });
    setup();
    expect(await screen.findByText(/Receiving goods is paused/)).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /Record Receipt/ })).toBeNull();
    expect(screen.getByRole('button', { name: /Reconciliation Excel/ })).toBeEnabled();
  });

  it('flags a historical fractional return as recorded', async () => {
    const data = fixture();
    data.returns[0] = { ...data.returns[0], returnedQty: 0.5, unit: 'BAG', breaksWholeUnitRule: true };
    apiGet.mockResolvedValue(data);
    setup();
    expect(await screen.findByText(/Recorded before whole-unit checking was added/)).toBeInTheDocument();
  });

  it('shows UTC timestamps in India time', () => {
    expect(formatUtcAsIst('2026-10-13 14:10:00.000')).toMatch(/13 Oct 2026, 07:40\s?pm/i);
  });

  it('shows an error state when the endpoint fails', async () => {
    apiGet.mockRejectedValue(new Error('boom'));
    setup();
    expect(await screen.findByText('boom')).toBeInTheDocument();
  });
});

describe('TripStockReconciliationSection (P28a) — unexpected response', () => {
  it('renders nothing when the response is not the trip read model (older backend)', async () => {
    apiGet.mockReset();
    apiGet.mockResolvedValue([]);
    const { container } = setup();
    await new Promise((r) => setTimeout(r, 20));
    expect(container).toBeEmptyDOMElement();
  });
});

describe('TripStockReconciliationSection (P28a) — recorded quantities are never rounded', () => {
  it('displayDecimals keeps the unit decimals for whole values and shows the recorded decimals otherwise', async () => {
    const { displayDecimals, formatQty } = await import('@/components/vehiclePlans/TripStockReconciliationSection');
    expect(displayDecimals(3, 0)).toBe(0);
    expect(displayDecimals(2.5, 0)).toBe(1);
    expect(displayDecimals(0.125, 0)).toBe(3);
    expect(displayDecimals(4, 3)).toBe(3);
    expect(formatQty(2.5, 0)).toBe('2.5');
    expect(formatQty(0.5, 0)).toBe('0.5');
  });

  it('a 2.5 BAG restocked total renders as 2.5, not 3', async () => {
    const data = fixture();
    data.products[0] = { ...data.products[0], restockedQty: 2.5, pendingReturnQty: 0.5 };
    apiGet.mockReset();
    apiGet.mockResolvedValue(data);
    const { container } = setup();
    await screen.findByText('Outstanding quantities');
    const row = within(container.querySelector('table') as HTMLTableElement).getAllByRole('row')[1];
    expect(within(row).getByText('2.5')).toBeInTheDocument();
    expect(within(row).getByText('0.5')).toBeInTheDocument();
  });
});

/** P28b follow-up — product rows say what their lines say; "outstanding" only exists after Complete Plan. */
describe('TripStockReconciliationSection — product status wording', () => {
  beforeEach(() => { apiGet.mockReset(); apiPost.mockReset(); });

  function dispatched(): TripStockReconciliation {
    const d = fixture();
    d.plan.status = 'DISPATCHED';
    d.plan.completedAt = null;
    d.tripState = 'IN_TRANSIT';
    d.counts = { ...d.counts, linesOutstanding: 0 };
    d.products = d.products.map((p) => ({ ...p, outstandingLines: 0 })); // the server counts outstanding only once completed
    d.orders[2].lines[0] = { ...d.orders[2].lines[0], state: 'ON_VEHICLE' };
    return d;
  }

  it('a trip still out with goods not accepted shows "Awaiting return", never a green resolved badge (VP/00018 case)', async () => {
    apiGet.mockResolvedValue(dispatched());
    setup();
    expect((await screen.findAllByText('Awaiting return')).length).toBeGreaterThan(0);
    expect(screen.getAllByText('Trip in progress').length).toBeGreaterThan(0);
    expect(screen.queryByText('Accounted')).toBeNull();
    expect(screen.queryByText('Resolved')).toBeNull();
  });

  it('"Resolved" says return quantities are accounted for, damaged-held goods may still await a decision, and it is no sign-off', async () => {
    expect(RESOLVED_MEANING).toMatch(/return quantities are accounted for/);
    expect(RESOLVED_MEANING).toMatch(/Damaged \(held\) goods may still await a separate decision/);
    expect(RESOLVED_MEANING).toMatch(/not a reconciliation sign-off/);
    const d = fixture();
    d.tripState = 'ALL_ACCOUNTED';
    d.counts = { ...d.counts, linesOutstanding: 0 };
    d.orders[0].lines[0] = { ...d.orders[0].lines[0], state: 'ACCOUNTED', pendingReturnQty: 0, restockedQty: 4, damagedQty: 1 };
    d.orders[2].lines[0] = { ...d.orders[2].lines[0], state: 'DELIVERED', notAttemptedQty: 0, deliveredQty: 4 };
    d.products[1] = { ...d.products[1], pendingReturnQty: 0, damagedQty: 1, outstandingLines: 0 };
    apiGet.mockResolvedValue(d);
    const { container } = setup();
    expect((await screen.findAllByText('All return quantities resolved')).length).toBeGreaterThan(0);
    const resolved = screen.getAllByText('Resolved');
    expect(resolved.length).toBeGreaterThan(0);
    expect(resolved[0].closest('span[title]')?.getAttribute('title')).toBe(RESOLVED_MEANING);
    // visible on phones too (no hover there): the product row says the damaged goods still await a decision
    expect(screen.getAllByText('Includes damaged (held) — awaiting a separate decision').length).toBeGreaterThan(0);
    expect(screen.queryByText('Accounted')).toBeNull();
    expect(screen.queryByText('All quantities accounted')).toBeNull();
    // print carries the same meaning as a note, and uses the same line words
    const print = vi.spyOn(window, 'print').mockImplementation(() => {});
    await userEvent.setup().click(screen.getByRole('button', { name: /print \/ save pdf/i }));
    const report = await waitFor(() => { const r = document.body.querySelector('.tsr-print-root'); expect(r).not.toBeNull(); return r as HTMLElement; });
    expect(report.textContent).toContain(RESOLVED_MEANING);
    expect(report.textContent).toContain('All return quantities resolved');
    expect(within(report).getAllByText('Resolved').length).toBeGreaterThan(0);
    expect(report.textContent).not.toMatch(/Accounted/);
    print.mockRestore();
    void container;
  });

  it('derives the product badge from its least settled line', () => {
    const d = fixture();
    const [atta, rice] = d.products;
    expect(productStatus(d.orders, atta)).toMatchObject({ tone: 'danger', label: 'Not attempted' });
    expect(productStatus(d.orders, rice)).toMatchObject({ tone: 'warning', label: 'Awaiting return' }); // one delivered + one awaiting
    d.orders[1].lines[0] = { ...d.orders[1].lines[0], state: 'AWAITING_RETURN', pendingReturnQty: 2 };
    expect(productStatus(d.orders, rice).label).toBe('Awaiting return · 2 lines');
  });

  it('"Resolved" only when every not-accepted quantity has a record; plain delivery stays "Delivered"', () => {
    const d = fixture();
    const rice = d.products[1];
    d.orders[0].lines[0] = { ...d.orders[0].lines[0], state: 'ACCOUNTED', pendingReturnQty: 0, restockedQty: 5 };
    expect(productStatus(d.orders, rice)).toMatchObject({ tone: 'success', label: 'Resolved' });
    expect(productStatus(d.orders, rice).title).toMatch(/restocked, damaged \(held\) or written off/);
    d.orders[0].lines[0] = { ...d.orders[0].lines[0], state: 'DELIVERED' };
    expect(productStatus(d.orders, rice)).toMatchObject({ tone: 'success', label: 'Delivered' });
  });
});

describe('TripStockReconciliationSection — P28c1 product name shown once', () => {
  beforeEach(() => { apiGet.mockReset(); apiPost.mockReset(); });

  it('distinctSku hides an SKU that only repeats the name (spaces and case ignored) and keeps a real code', () => {
    expect(distinctSku(' भगर (BHAGAR)', 'भगर (BHAGAR)')).toBeNull();
    expect(distinctSku('Khobara anjeer', 'KHOBARA ANJEER')).toBeNull();
    expect(distinctSku('Rice  Premium', 'rice premium')).toBeNull();
    expect(distinctSku('Rice', 'R-1')).toBe('R-1');
    expect(distinctSku('Rice', '  ')).toBeNull();
    expect(distinctSku('Rice', null)).toBeNull();
  });

  it('screen and print show the product name once when the SKU repeats it; a real SKU is still shown', async () => {
    const d = fixture();
    d.products[1] = { ...d.products[1], productName: ' भगर (BHAGAR)', sku: 'भगर (BHAGAR)' };
    apiGet.mockResolvedValue(d);
    setup();
    await screen.findAllByText('A-25'); // the real code of the other product is still shown
    expect(screen.queryByText('भगर (BHAGAR)', { selector: 'span.text-xs' })).toBeNull();
    const print = vi.spyOn(window, 'print').mockImplementation(() => {});
    await userEvent.setup().click(screen.getByRole('button', { name: /print \/ save pdf/i }));
    const report = await waitFor(() => { const r = document.body.querySelector('.tsr-print-root'); expect(r).not.toBeNull(); return r as HTMLElement; });
    expect(report.textContent).not.toContain('(भगर (BHAGAR))');
    expect(report.textContent).toContain('भगर (BHAGAR)');
    expect(report.textContent).toContain('Atta 25 KG (A-25)');
    print.mockRestore();
  });
});

describe('TripStockReconciliationSection — P28d loading wording', () => {
  beforeEach(() => { apiGet.mockReset(); apiPost.mockReset(); });

  it('a trip dispatched with a confirmed loading check says so, never "not a confirmed load"', async () => {
    const d = fixture();
    d.loading = { evidence: 'CONFIRMED', label: 'Loaded: confirmed LC-3 by Admin One — every line as planned', checkLabel: 'LC-3' };
    apiGet.mockResolvedValue(d);
    setup();
    expect(await screen.findByText(/Loaded: confirmed LC-3 by Admin One — every line as planned\. The quantities below are the trip plan; loading was confirmed against it before dispatch\./)).toBeInTheDocument();
    expect(screen.queryByText(/not a confirmed load/)).toBeNull();
  });

  it('an emergency-bypass trip says "Loading not verified — emergency bypass"; an older trip keeps "not a confirmed load"', async () => {
    expect(loadingNote({ evidence: 'EMERGENCY_BYPASS', label: 'Loading not verified — emergency bypass' })).toMatch(/^Loading not verified — emergency bypass\. .*not checked before this dispatch/);
    expect(loadingNote({ evidence: 'NOT_RECORDED', label: 'Loading not recorded (dispatched before loading confirmation started)' }))
      .toBe('Loading not recorded (dispatched before loading confirmation started), so every quantity below is the trip plan, not a confirmed load.');
  });
});
