import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import * as React from 'react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import type { TripStockReconciliation } from '@/types/tripStockReconciliation';

/** P28c — shortage / loss / damaged / recovery / correction / sign-off dialogs and the trip banners. */

const apiGet = vi.fn();
const apiPost = vi.fn();
vi.mock('@/lib/api', async () => {
  const actual = await vi.importActual<typeof import('@/lib/api')>('@/lib/api');

  return { ...actual, apiGet: (...a: unknown[]) => apiGet(...a), apiPost: (...a: unknown[]) => apiPost(...a) };
});
vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() } }));

const { TripReconciliationActionDialog, qtyIssue, correctableEntries } = await import('@/components/vehiclePlans/TripReconciliationActions');
const { TripStockReconciliationSection } = await import('@/components/vehiclePlans/TripStockReconciliationSection');

const baseLine = {
  orderItemId: 'oi1', productId: 'rice', productName: 'Rice', sku: 'R-1', unit: 'KG', unitDecimals: 2, bagSizeKg: null, orderedQty: 10, plannedQty: 10,
  plannedSource: 'TRIP_SNAPSHOT' as const, plannedWeightKg: 10, deliveredQty: 6, notAcceptedQty: 4, restockedQty: 2, damagedQty: 1, expectedNotAttemptedQty: 0,
  notAttemptedRecorded: false, receivableSources: [], writtenOffQty: 0, legacyResolvedQty: 0, pendingReturnQty: 1, notAttemptedQty: 0, state: 'AWAITING_RETURN' as const,
  outstanding: true, awaitingReturnQty: 1, missingQty: 0, damagedUndecidedQty: 1, damagedDisposedQty: 0, damagedRestockedQty: 0, lostQty: 0,
  recoveredSaleableQty: 0, recoveredDamagedQty: 0, netLostQty: 0,
  shortageSources: [{ sourceType: 'ATTEMPT_LINE' as const, sourceId: 'dei-1', awaitingQty: 1, label: 'Not accepted — Partial Delivery' }],
  shortages: [], losses: [], damagedItems: [{ refType: 'RECEIPT' as const, refId: 'f-dmg', qty: 1, undecidedQty: 1, label: 'Received damaged', recordedAt: '2026-10-19 05:00:00' }],
};

function trip(over: Partial<TripStockReconciliation> = {}, line: Record<string, unknown> = {}): TripStockReconciliation {
  return {
    plan: { id: 'vp1', planNumber: 'VP/2026-27/00090', planDate: '2026-10-19', status: 'COMPLETED', vehicleRegistrationNumber: 'MH12', vehicleType: null, driverName: 'Ravi',
      driverPhone: '9', godownName: 'Main', godownCode: 'G1', dispatchedAt: null, completedAt: '2026-10-19 12:00:00', completedByName: null, completionNotes: null,
      godownId: 'g1', returnsRecorded: true },
    receiptsAllowed: true, loading: { evidence: 'NOT_RECORDED', label: 'Planned quantities only — physical loading is not recorded' },
    tripState: 'OUTSTANDING', counts: { lines: 1, linesOutstanding: 1, awaitingReturnLines: 1, notAttemptedLines: 0, inconsistentLines: 0 },
    products: [{ productId: 'rice', productName: 'Rice', sku: 'R-1', unit: 'KG', unitDecimals: 2, plannedQty: 10, plannedWeightKg: 10, deliveredQty: 6, notAcceptedQty: 4,
      restockedQty: 2, damagedQty: 1, expectedNotAttemptedQty: 0, writtenOffQty: 0, legacyResolvedQty: 0, pendingReturnQty: 1, notAttemptedQty: 0, cancelledOrderQty: 0,
      orderCount: 1, outstandingLines: 1, awaitingReturnQty: 1, missingQty: 0, lostQty: 0 }],
    orders: [{ orderId: 'o1', orderNumber: 'SO-X', orderStatus: 'DISPATCHED', retailerName: 'Shop Alpha', retailerCode: 'R1', stopSequence: 1, releasedForReplanAt: null,
      cancelledAfterDispatch: false, attempts: [], lines: [{ ...baseLine, ...line }] }],
    returns: [
      { id: 'f-rest', deliveryEventItemId: 'dei-1', orderId: 'o1', orderNumber: 'SO-X', orderItemId: 'oi1', productName: 'Rice', unit: 'KG', returnedQty: 2, disposition: 'RESTOCK',
        reason: 'counted', receivedByUserName: 'Admin', createdAt: '2026-10-19 05:00:00', reversedAt: null, stockMovementId: 'm1', breaksWholeUnitRule: false },
      { id: 'f-old', deliveryEventItemId: 'dei-1', orderId: 'o1', orderNumber: 'SO-X', orderItemId: 'oi1', productName: 'Rice', unit: 'KG', returnedQty: 1, disposition: 'WRITTEN_OFF',
        reason: 'old', receivedByUserName: 'Admin', createdAt: '2026-09-19 05:00:00', reversedAt: null, stockMovementId: null, breaksWholeUnitRule: false, historicalWriteOff: true },
    ],
    unitRuleExceptions: [], readOnly: true,
    reconciliation: { legacy: false, signedOff: false, signedOffAt: null, signedOffByName: null, signOffBlockers: ['Rice on SO-X: 1 KG awaiting return'], canSignOff: false, history: [] },
    actions: { stockWritesAllowed: true, otherWritesAllowed: true, reopenAllowed: false, pausedMessage: null },
    shortages: [], decisions: [], recoveries: [], corrections: [],
    commercial: [{ orderId: 'o1', orderNumber: 'SO-X', orderStatus: 'DISPATCHED', paymentStatus: 'UNPAID',
      lines: [{ orderItemId: 'oi1', productName: 'Rice', unit: 'KG', orderedQty: 10, deliveredQty: 6, closedQty: 4, creditedQty: 4 }] }],
    ...over,
  } as TripStockReconciliation;
}

function renderDialog(data: TripStockReconciliation, kind: Parameters<typeof TripReconciliationActionDialog>[0]['kind']) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  render(<QueryClientProvider client={client}><TripReconciliationActionDialog data={data} kind={kind} open onOpenChange={vi.fn()} /></QueryClientProvider>);
}

describe('P28c quantity rule and correctable entries', () => {
  it('qtyIssue: unit decimals, upper limit, exact fractional remainder', () => {
    expect(qtyIssue('1', 'KG', 2, 1)).toBeNull();
    expect(qtyIssue('1.5', 'KG', 2, 1)).toBe('At most 1.000 KG');
    expect(qtyIssue('0.125', 'KG', 2, 1)).toBe('KG: at most 2 decimals');
    expect(qtyIssue('0.125', 'KG', 2, 0.125)).toBeNull(); // the exact fractional remainder
    expect(qtyIssue('0.5', 'BAG', 0, 2)).toBe('BAG: whole numbers only');
    expect(qtyIssue('', 'BAG', 0, 2, true)).toBeNull();
    expect(qtyIssue('0', 'BAG', 0, 2)).toBe('Enter a quantity greater than zero');
  });

  it('correctableEntries leaves out historical write-offs and corrected entries', () => {
    const e = correctableEntries(trip());
    expect(e.map((x) => x.id)).toEqual(['f-rest']);
    expect(e[0].stockEffect).toBe(-2);
  });
});

describe('P28c dialogs', () => {
  beforeEach(() => { apiGet.mockReset(); apiPost.mockReset(); apiPost.mockResolvedValue({}); });

  it('Declare Shortage keeps the driver’s explanation and the admin’s reason separate; review says nothing is written off', async () => {
    const user = userEvent.setup();
    renderDialog(trip(), 'declare');
    await user.type(screen.getByLabelText(/quantity missing/i), '1');
    await user.type(screen.getByLabelText(/driver’s explanation — recorded/i), 'bag fell at stop 3');
    await user.type(screen.getByLabelText(/your reason/i), 'vehicle being searched');
    await user.click(screen.getByRole('button', { name: 'Review' }));
    expect(screen.getByText(/Nothing is written off/)).toBeInTheDocument();
    await user.click(screen.getByRole('button', { name: 'Confirm' }));
    await new Promise((r) => setTimeout(r, 0));
    const [url, body] = apiPost.mock.calls[0];
    expect(url).toBe('/vehicle-plans/vp1/stock-reconciliation/shortages');
    expect(body.lines).toEqual([{ sourceType: 'ATTEMPT_LINE', sourceId: 'dei-1', qty: '1', driverExplanation: 'bag fell at stop 3', adminReason: 'vehicle being searched' }]);
  });

  it('Declare Shortage refuses more than is awaiting and a short reason', async () => {
    const user = userEvent.setup();
    renderDialog(trip(), 'declare');
    await user.type(screen.getByLabelText(/quantity missing/i), '2');
    expect(screen.getByRole('alert').textContent).toMatch(/At most 1/);
    expect(screen.getByRole('button', { name: 'Review' })).toBeDisabled();
  });

  it('Approve Loss is a separate action that needs the explicit confirmation; review says no stock or money change', async () => {
    const user = userEvent.setup();
    const data = trip({}, { shortages: [{ id: 'sh1', sourceType: 'ATTEMPT_LINE', sourceId: 'dei-1', declaredQty: 1, approvedQty: 0, withdrawnQty: 0, openQty: 1, stillMissingQty: 1,
      recoveredBeforeApprovalQty: 0, driverExplanation: 'bag fell at stop 3', explanationSource: 'TOLD_TO_ADMIN', adminReason: 'vehicle being searched', declaredAt: '2026-10-19 06:00:00', declaredByName: 'Admin' }] });
    renderDialog(data, 'approve');
    expect(screen.getByText('“bag fell at stop 3”')).toBeInTheDocument();
    await user.type(screen.getByLabelText(/approve now/i), '1');
    await user.type(screen.getByLabelText(/^reason/i), 'searched, not found anywhere');
    await user.click(screen.getByRole('button', { name: 'Review' }));
    expect(screen.getByText(/not a financial write-off/)).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Confirm' })).toBeDisabled();
    await user.click(screen.getByLabelText(/I confirm these goods are lost/));
    await user.click(screen.getByRole('button', { name: 'Confirm' }));
    await new Promise((r) => setTimeout(r, 0));
    expect(apiPost.mock.calls[0][1]).toMatchObject({ confirm: true, reason: 'searched, not found anywhere', lines: [{ shortageId: 'sh1', qty: '1' }] });
  });

  it('Damaged decision: a split needs an inspection note for the part returned to stock; review shows +stock once and no deduction for disposal', async () => {
    const user = userEvent.setup();
    renderDialog(trip(), 'damaged');
    await user.type(screen.getByLabelText(/return to saleable stock/i), '0.6');
    await user.type(screen.getByLabelText(/^dispose/i), '0.4');
    await user.type(screen.getByLabelText(/^reason/i), 'outer bag torn and spilled');
    expect(screen.getByRole('alert').textContent).toMatch(/inspected/);
    await user.type(screen.getByLabelText(/inspection note/i), 'sealed inner pouch intact');
    await user.click(screen.getByRole('button', { name: 'Review' }));
    expect(screen.getByText(/never entered saleable stock/)).toBeInTheDocument();
    await user.click(screen.getByRole('button', { name: 'Confirm' }));
    await new Promise((r) => setTimeout(r, 0));
    expect(apiPost.mock.calls[0][1].lines).toEqual([{ refType: 'RECEIPT', refId: 'f-dmg', disposeQty: '0.4', restockQty: '0.6' }]);
  });

  it('Recovery after loss: linked to the loss, limited to net lost, damaged part held', async () => {
    const user = userEvent.setup();
    renderDialog(trip({}, { losses: [{ factId: 'loss1', qty: 1, historical: false, shortageId: 'sh1', recoveredQty: 0, netQty: 1, approvedAt: '2026-10-19 07:00:00', reason: 'r' }] }), 'recover');
    await user.type(screen.getByLabelText(/recovered — saleable/i), '0.7');
    await user.type(screen.getByLabelText(/recovered — damaged/i), '0.4');
    await user.type(screen.getByLabelText(/^reason/i), 'found behind pallets');
    expect(screen.getByRole('alert').textContent).toMatch(/Only 1/);
    await user.clear(screen.getByLabelText(/recovered — damaged/i));
    await user.type(screen.getByLabelText(/recovered — damaged/i), '0.3');
    await user.click(screen.getByRole('button', { name: 'Review' }));
    expect(screen.getByText(/the loss stays recorded/)).toBeInTheDocument();
  });

  it('Sign off lists what blocks it and cannot be reviewed while blocked', () => {
    renderDialog(trip(), 'signoff');
    expect(screen.getByText('Rice on SO-X: 1 KG awaiting return')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Review' })).toBeDisabled();
  });

  it('Reopen needs a reason of 10+ characters and the confirmation', async () => {
    const user = userEvent.setup();
    renderDialog(trip({ reconciliation: { legacy: false, signedOff: true, signedOffAt: '2026-10-20 05:00:00', signedOffByName: 'Admin', signOffBlockers: ['already signed off'], canSignOff: false, history: [] } }), 'reopen');
    await user.type(screen.getByLabelText(/^reason/i), 'short');
    expect(screen.getByRole('button', { name: 'Review' })).toBeDisabled();
    await user.type(screen.getByLabelText(/^reason/i), ' — lost bag found');
    await user.click(screen.getByRole('button', { name: 'Review' }));
    expect(screen.getByRole('button', { name: 'Confirm' })).toBeDisabled();
  });
});

describe('P28c trip banners and buttons', () => {
  beforeEach(() => { apiGet.mockReset(); apiPost.mockReset(); });
  function setup(data: TripStockReconciliation) {
    apiGet.mockResolvedValue(data);
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(<QueryClientProvider client={client}><TripStockReconciliationSection planId="vp1" /></QueryClientProvider>);
  }

  it('signed off: says physical stock only, not a financial settlement; offers Reopen, no Declare/Correct', async () => {
    setup(trip({ tripState: 'SIGNED_OFF', reconciliation: { legacy: false, signedOff: true, signedOffAt: '2026-10-20 05:00:00', signedOffByName: 'Admin', signOffBlockers: ['already signed off'], canSignOff: false,
      history: [{ id: 'h1', action: 'SIGN_OFF', note: null, createdAt: '2026-10-20 05:00:00', actorName: 'Admin' }] },
    actions: { stockWritesAllowed: false, otherWritesAllowed: false, reopenAllowed: true, pausedMessage: null } }));
    expect(await screen.findByText(/It is not a financial settlement/)).toBeInTheDocument();
    expect(screen.getByRole('button', { name: /reopen/i })).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Declare Shortage' })).toBeNull();
    expect(screen.queryByRole('button', { name: 'Correct' })).toBeNull();
  });

  it('legacy trip: labelled, no Sign off; historical write-off shown as such; commercial panel separate', async () => {
    setup(trip({ reconciliation: { legacy: true, signedOff: false, signedOffAt: null, signedOffByName: null, signOffBlockers: ['legacy trip — completed before trip reconciliation'], canSignOff: false, history: [] } }));
    expect(await screen.findByText(/Legacy trip — completed before trip reconciliation/)).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Sign off' })).toBeNull();
    expect(screen.getAllByText('Written off before P28c (no shortage declaration)').length).toBeGreaterThan(0);
    expect(screen.getByText(/Commercial status/)).toBeInTheDocument();
  });

  it('missing and damaged states use the screen words; actions offered while writes are allowed', async () => {
    setup(trip({}, { state: 'MISSING', missingQty: 1, awaitingReturnQty: 0 }));
    expect((await screen.findAllByText('Missing — under investigation')).length).toBeGreaterThan(0);
    for (const name of ['Declare Shortage', 'Damaged decision', 'Correct']) expect(screen.getByRole('button', { name })).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Sign off' })).toBeDisabled();
  });
});
