import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import * as React from 'react';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi } from 'vitest';

/**
 * P21 — the driver's single "Delivered" button and the Delivered screen (Full / Partial / Cancel Delivery + payment).
 * Replaces the Phase 6B/6E3A/7D/7E3F tests of the old Delivered/Failed/Skip dialog with the same invariants:
 * only server-granted actions, nothing saved before the final confirm, one idempotency key per confirmed review
 * (reused on retry), no optimistic marking, real photo/signature capture, structured POD exceptions, and quantities
 * capped by what the server says this attempt may deliver. Every amount shown comes from the (mocked) server quote.
 */

const apiGet = vi.fn();
const apiPost = vi.fn();
vi.mock('@/lib/api', async () => {
  const actual = await vi.importActual<typeof import('@/lib/api')>('@/lib/api');
  return { ...actual, apiGet: (...a: unknown[]) => apiGet(...a), apiPost: (...a: unknown[]) => apiPost(...a) };
});
vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() } }));
const { toast } = await import('sonner');
vi.mock('@/components/vehiclePlans/DeliveryRouteMap', () => ({ DeliveryRouteMap: () => <div data-testid="mock-map" /> }));

const { DriverPlanDetailPage } = await import('@/pages/DriverPlanDetailPage');

// ---------------------------------------------------------------------------------------------------- fixtures
function item(o: Record<string, unknown> = {}) {
  return {
    orderItemId: 'oi1', productName: 'Tea 250 g', sku: 'TEA', unit: 'PCS', quantity: 4, cumulativeDeliveredQty: 0, remainingQty: 4,
    thisTripPlannedQty: 4, thisTripDeliveredQty: 0, thisTripRejectedQty: 0, thisTripConsumedQty: 0, thisTripRemainingQty: 4, ...o,
  };
}
function order(o: Record<string, unknown> = {}) {
  return {
    orderId: 'o1', orderNumber: 'SO/1', items: [item(), item({ orderItemId: 'oi2', productName: 'Toor Dal', sku: 'DAL', unit: 'KG', quantity: 2.5, remainingQty: 2.5, thisTripPlannedQty: 2.5, thisTripRemainingQty: 2.5 })],
    status: 'OUT_FOR_DELIVERY', allowedActions: ['DELIVERED', 'FAILED', 'SKIPPED'], deliveredAt: null, latestEvent: null, needsReconciliation: false, ...o,
  };
}
function plan(orders = [order()]) {
  return {
    id: 'p1', planNumber: 'VP/1', planDate: '2026-10-02', status: 'DISPATCHED', vehicleRegistrationNumber: 'MH00', vehicleType: null,
    driverName: 'D', driverPhone: '9', routeName: null, areaName: null, stopCount: 1, orderCount: orders.length, startingLocation: null,
    stops: [{ id: 's1', sequence: 1, retailer: { id: 'r1', name: 'Shop One', code: 'S1' }, deliveryAddress: null, latitude: null, longitude: null,
      locationAvailable: false, retailerPhone: null, arrivedAt: '2026-10-02T05:00:00Z', canRecordArrival: false, orders, orderCount: orders.length,
      value: 0, quantity: 0, weightKg: 0, volumeLtr: 0 }],
  };
}
const LINES = [
  { orderItemId: 'oi1', productName: 'Tea 250 g', sku: 'TEA', unit: 'PCS', unitDecimals: 0, orderedQty: 4, previouslyDeliveredQty: 0, closedQty: 0, thisTripPlannedQty: 4, eligibleQty: 4, unitPrice: 100, discountPercent: 0, taxRate: 0, lineTotal: 400, isFreeItem: false },
  { orderItemId: 'oi2', productName: 'Toor Dal', sku: 'DAL', unit: 'KG', unitDecimals: 3, orderedQty: 2.5, previouslyDeliveredQty: 0, closedQty: 0, thisTripPlannedQty: 2.5, eligibleQty: 2.5, unitPrice: 62.5, discountPercent: 0, taxRate: 5, lineTotal: 156.25, isFreeItem: false },
];
function quote(outcome: string, accepted: Record<string, number> = {}, money: Record<string, unknown> = {}) {
  const lines = LINES.map((l) => {
    const acc = outcome === 'FULL' ? l.eligibleQty : outcome === 'CANCELLED' ? 0 : accepted[l.orderItemId] ?? 0;
    return { ...l, acceptedQty: acc, unacceptedQty: l.eligibleQty - acc, acceptedValue: Math.round(l.lineTotal * acc / l.orderedQty * 100) / 100, unacceptedValue: Math.round(l.lineTotal * (l.eligibleQty - acc) / l.orderedQty * 100) / 100 };
  });
  const acceptedValue = lines.reduce((a, l) => a + l.acceptedValue, 0);
  return {
    orderId: 'o1', orderNumber: 'SO/1', planNumber: 'VP/1', retailer: { name: 'Shop One', code: 'S1' }, outcome, lines,
    totals: { acceptedQty: 0, unacceptedQty: 0, acceptedValue, unacceptedValue: 556.25 - acceptedValue },
    money: { invoiced: true, invoiceNumber: 'INV/1', billedAmount: 556.25, creditNotesIssued: 0, paymentsReceived: 0, refundsPaid: 0, moneyRetained: 0,
      pendingCheques: 0, invoiceOutstanding: 556.25, refundDue: 0, deliveredValueToDate: acceptedValue, notYetDeliveredValue: 556.25 - acceptedValue,
      collectibleNow: outcome === 'CANCELLED' ? 0 : acceptedValue, ...money },
    paymentAllowed: outcome !== 'CANCELLED', fullyDeliveredAfter: outcome === 'FULL',
    upi: outcome === 'CANCELLED' ? null : upiConfig,
    responsiblePerson: { userId: 'u-drv', driverId: 'd1', name: 'Ramesh Driver' },
  };
}
function completion(o: Record<string, unknown> = {}) {
  return { orderId: 'o1', status: 'DELIVERED', allowedActions: [], deliveredAt: null, eventId: 'evt-1', latestEvent: null, needsReconciliation: false,
    deliveryProgress: 'FULL', items: [], eventType: 'DELIVERED', outcome: 'FULL', outcomeReason: null,
    collection: { id: 'c1', method: 'CASH', amount: 556.25, status: 'RECORDED', reference: null, chequeBank: null, chequeDate: null, paymentId: 'pay1', acceptedValue: 556.25, unacceptedValue: 0, deliveredValueToDate: 556.25, collectibleAmount: 556.25, invoiceOutstandingBefore: 556.25, invoiceOutstandingAfter: 0, recordedAt: '', resolvedAt: null, resolvedByName: null, resolutionNote: null }, ...o };
}

let upiConfig: { upiId: string | null; payeeName: string | null; configured: boolean } = { upiId: 'dummy-test-only-a@dummybank', payeeName: 'DUMMY Synthetic Distributors (test only)', configured: true };

/** Routes apiPost by URL: quotes are computed from the request; complete-delivery uses `onComplete`. */
function serverWith(onComplete: (body: Record<string, unknown>) => unknown = () => completion(), moneyOverride: Record<string, unknown> = {}) {
  apiPost.mockImplementation(async (url: string, body: Record<string, unknown>) => {
    if (url.endsWith('/delivery-quote')) {
      const acc = Object.fromEntries(((body.items as Array<{ orderItemId: string; acceptedQty: string }>) ?? []).map((i) => [i.orderItemId, Number(i.acceptedQty)]));
      return quote(body.outcome as string, acc, moneyOverride);
    }
    if (url.endsWith('/complete-delivery')) return onComplete(body);
    throw new Error('unexpected POST ' + url);
  });
}
const writes = () => apiPost.mock.calls.filter(([url]) => !String(url).endsWith('/delivery-quote'));

function setup(p = plan()) {
  apiGet.mockResolvedValue(p);
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(
    <QueryClientProvider client={client}>
      <MemoryRouter initialEntries={['/my-deliveries/p1']}>
        <Routes><Route path="/my-deliveries/:id" element={<DriverPlanDetailPage />} /></Routes>
      </MemoryRouter>
    </QueryClientProvider>,
  );
}
type User = ReturnType<typeof userEvent.setup>;
async function openSheet(user: User) {
  await user.click(await screen.findByRole('button', { name: /^delivered$/i }));
  return screen.findByTestId('delivery-sheet');
}
async function podExceptions(user: User) {
  await user.click(screen.getByLabelText(/i could not take a delivery photo/i));
  await user.type(screen.getByLabelText(/reason \(required\)/i), 'No camera');
  await user.click(screen.getByLabelText(/customer unable to sign/i));
  const r = screen.getAllByLabelText(/reason \(required\)/i);
  await user.type(r[r.length - 1], 'Declined');
}
async function fullToReview(user: User, method: RegExp = /^cash/i) {
  await openSheet(user);
  await user.click(await screen.findByTestId('choose-full'));
  await screen.findByTestId('delivery-summary');
  await user.click(screen.getByRole('button', { name: /continue to proof/i }));
  await podExceptions(user);
  await user.click(screen.getByRole('button', { name: /continue to payment/i }));
  await user.click(screen.getByRole('radio', { name: method }));
  await user.click(screen.getByRole('button', { name: /review before saving/i }));
  await screen.findByTestId('delivery-review');
}

beforeEach(() => {
  apiGet.mockReset(); apiPost.mockReset(); vi.mocked(toast.success).mockReset();
  upiConfig = { upiId: 'dummy-test-only-a@dummybank', payeeName: 'DUMMY Synthetic Distributors (test only)', configured: true };
});

// ------------------------------------------------------------------------------------------------- route screen
describe('Route screen — one Delivered button', () => {
  it('shows a single Delivered button (no Failed / Skip) only when the server grants it', async () => {
    setup(plan([order(), order({ orderId: 'o2', orderNumber: 'SO/2', allowedActions: [] })]));
    expect(await screen.findAllByRole('button', { name: /^delivered$/i })).toHaveLength(1);
    expect(screen.queryByRole('button', { name: /^failed$/i })).toBeNull();
    expect(screen.queryByRole('button', { name: /^skip$/i })).toBeNull();
  });

  it('nothing left on this trip: a note instead of the button', async () => {
    setup(plan([order({ items: [item({ thisTripRemainingQty: 0, thisTripRejectedQty: 4, thisTripConsumedQty: 4 })] })]));
    expect(await screen.findByText(/nothing left to deliver for this order on this trip/i)).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /^delivered$/i })).toBeNull();
  });

  it('historical Failed / Skipped attempts keep their badges; new outcomes show Partly delivered / Delivery cancelled', async () => {
    setup(plan([
      order({ orderId: 'a', orderNumber: 'SO/A', latestEvent: { type: 'FAILED', occurredAt: '', reason: 'SHOP_CLOSED', notes: null } }),
      order({ orderId: 'b', orderNumber: 'SO/B', latestEvent: { type: 'SKIPPED', occurredAt: '', reason: null, notes: null } }),
      order({ orderId: 'c', orderNumber: 'SO/C', latestEvent: { type: 'DELIVERED', occurredAt: '', reason: null, notes: null, outcome: 'PARTIAL', outcomeReason: 'CUSTOMER_REFUSED' } }),
      order({ orderId: 'd', orderNumber: 'SO/D', latestEvent: { type: 'FAILED', occurredAt: '', reason: 'GOODS_DAMAGED', notes: null, outcome: 'CANCELLED', outcomeReason: 'GOODS_DAMAGED' } }),
    ]));
    expect(await screen.findByText(/failed: shop closed/i)).toBeInTheDocument();
    expect(screen.getByText(/^skipped$/i)).toBeInTheDocument();
    expect(screen.getByText(/partly delivered/i)).toBeInTheDocument();
    expect(screen.getByText(/delivery cancelled: goods damaged/i)).toBeInTheDocument();
  });
});

// ----------------------------------------------------------------------------------------------- opening/closing
describe('Delivered screen — nothing is saved until the final confirm', () => {
  it('tapping Delivered only opens the screen: Full / Partial / Cancel, and only a read-only quote is requested', async () => {
    const user = userEvent.setup();
    serverWith();
    setup();
    await openSheet(user);
    expect(await screen.findByTestId('choose-full')).toBeEnabled();
    expect(screen.getByTestId('choose-partial')).toBeEnabled();
    expect(screen.getByTestId('choose-cancel')).toBeEnabled();
    expect(apiPost.mock.calls.map(([u]) => u)).toEqual(['/driver/vehicle-plans/p1/orders/o1/delivery-quote']);
    expect(writes()).toHaveLength(0);
  });

  it('Close leaves without saving; reopening starts fresh', async () => {
    const user = userEvent.setup();
    serverWith();
    setup();
    await openSheet(user);
    await user.click(await screen.findByTestId('choose-partial'));
    await user.type(screen.getByLabelText(/accepted now \(pcs\)/i), '3');
    await user.click(screen.getByRole('button', { name: /^close$/i }));
    await waitFor(() => expect(screen.queryByTestId('delivery-sheet')).toBeNull());
    expect(writes()).toHaveLength(0);
    expect(toast.success).not.toHaveBeenCalled();
    await openSheet(user);
    expect(await screen.findByTestId('choose-full')).toBeInTheDocument();
  });
});

// ----------------------------------------------------------------------------------------------------------- FULL
describe('Full Delivery', () => {
  it('server summary → proof → Cash → review → confirm sends exactly the reviewed quantities, payment and amount', async () => {
    const user = userEvent.setup();
    serverWith();
    setup();
    await openSheet(user);
    await user.click(await screen.findByTestId('choose-full'));
    const summary = await screen.findByTestId('delivery-summary');
    expect(within(summary).getByText('Tea 250 g')).toBeInTheDocument();
    expect(within(summary).getAllByText('₹556.25').length).toBeGreaterThan(0);
    await user.click(screen.getByRole('button', { name: /continue to proof/i }));
    // real capture controls, not only exceptions (regression of old test 39)
    expect(screen.getByRole('button', { name: /add photo/i })).toBeInTheDocument();
    expect(document.querySelector('canvas')).not.toBeNull();
    expect(screen.getByRole('button', { name: /continue to payment/i })).toBeDisabled();
    await podExceptions(user);
    await user.click(screen.getByRole('button', { name: /continue to payment/i }));
    expect(screen.getByTestId('due-now')).toHaveTextContent('₹556.25');
    await user.click(screen.getByRole('radio', { name: /^cash/i }));
    expect(screen.getByLabelText(/amount collected/i)).toHaveValue('556.25');
    await user.click(screen.getByRole('button', { name: /review before saving/i }));
    await screen.findByTestId('delivery-review');
    expect(writes()).toHaveLength(0);

    await user.click(screen.getByTestId('confirm-delivery'));
    await waitFor(() => expect(writes()).toHaveLength(1));
    const [url, body] = writes()[0];
    expect(url).toBe('/driver/vehicle-plans/p1/orders/o1/complete-delivery');
    expect(body).toMatchObject({
      outcome: 'FULL', reason: null, notes: null, reviewedCollectibleAmount: '556.25',
      payment: { method: 'CASH', amount: '556.25' },
      items: [{ orderItemId: 'oi1', acceptedQty: '4', unacceptedQty: '0' }, { orderItemId: 'oi2', acceptedQty: '2.5', unacceptedQty: '0' }],
      photoExceptionFlag: true, photoExceptionReason: 'No camera', signatureExceptionFlag: true, signatureExceptionReason: 'Declined',
    });
    expect(body.idempotencyKey).toMatch(/^[0-9a-f-]{36}$/);
    expect(await screen.findByTestId('delivery-done')).toHaveTextContent(/delivery saved/i);
    // not optimistic: the toast + route refetch happen only when the driver closes the confirmation
    expect(toast.success).not.toHaveBeenCalled();
    const gets = apiGet.mock.calls.length;
    await user.click(screen.getByRole('button', { name: /^done$/i }));
    await waitFor(() => expect(toast.success).toHaveBeenCalledWith('Delivery saved.'));
    await waitFor(() => expect(apiGet.mock.calls.length).toBeGreaterThan(gets));
  });

  it('a network timeout keeps the same key and payload for Retry, and Back is unavailable until it resolves', async () => {
    const user = userEvent.setup();
    let calls = 0;
    serverWith(() => { calls += 1; if (calls === 1) throw Object.assign(new Error('timeout'), { isAxiosError: true, code: 'ECONNABORTED' }); return completion(); });
    setup();
    await fullToReview(user);
    await user.click(screen.getByTestId('confirm-delivery'));
    const retry = await screen.findByRole('button', { name: /^retry$/i });
    expect(screen.queryByRole('button', { name: /^back$/i })).toBeNull();
    await user.click(retry);
    await screen.findByTestId('delivery-done');
    expect(writes()).toHaveLength(2);
    expect(writes()[1][1]).toEqual(writes()[0][1]);
  });

  it('a stale review (server 409) saves nothing and "Review again" reloads the server quote with a fresh key', async () => {
    const user = userEvent.setup();
    let calls = 0;
    serverWith(() => {
      calls += 1;
      if (calls === 1) throw Object.assign(new Error('409'), { isAxiosError: true, response: { status: 409, data: { error: { message: 'The amount due changed since you reviewed it. Please go back and review again.' } } } });
      return completion();
    });
    setup();
    await fullToReview(user);
    await user.click(screen.getByTestId('confirm-delivery'));
    expect(await screen.findByText(/nothing was saved/i)).toBeInTheDocument();
    const quotesBefore = apiPost.mock.calls.length - writes().length;
    await user.click(screen.getByRole('button', { name: /review again/i }));
    await screen.findByTestId('delivery-summary');
    expect(apiPost.mock.calls.length - writes().length).toBe(quotesBefore + 1);
    await user.click(screen.getByRole('button', { name: /continue to proof/i }));
    await user.click(screen.getByRole('button', { name: /continue to payment/i }));
    await user.click(screen.getByRole('button', { name: /review before saving/i }));
    await user.click(await screen.findByTestId('confirm-delivery'));
    await screen.findByTestId('delivery-done');
    expect(writes()[1][1].idempotencyKey).not.toBe(writes()[0][1].idempotencyKey);
  });
});

// -------------------------------------------------------------------------------------------------------- PARTIAL
describe('Help inside the Delivered screen (P22)', () => {
  it('opens as a layer over the sheet; closing it (button or Escape) keeps every entry and the sheet stays open', async () => {
    const user = userEvent.setup();
    serverWith();
    setup();
    await openSheet(user);
    await user.click(await screen.findByTestId('choose-partial'));
    await user.type(screen.getByLabelText(/accepted now \(pcs\)/i), '3');
    await user.click(screen.getByTestId('delivery-help'));
    const panel = await screen.findByTestId('ask-sadms-panel');
    expect(within(panel).getByText('SADMS Help Assistant')).toBeInTheDocument();
    await user.click(within(panel).getByTestId('ask-close'));
    expect(screen.queryByTestId('ask-sadms-panel')).not.toBeInTheDocument();
    expect(screen.getByLabelText(/accepted now \(pcs\)/i)).toHaveValue('3');
    await user.click(screen.getByTestId('delivery-help'));
    await screen.findByTestId('ask-sadms-panel');
    await user.keyboard('{Escape}');
    expect(screen.queryByTestId('ask-sadms-panel')).not.toBeInTheDocument();
    expect(screen.getByTestId('delivery-sheet')).toBeInTheDocument();
    expect(screen.getByLabelText(/accepted now \(pcs\)/i)).toHaveValue('3');
    expect(writes()).toHaveLength(0);
  });
});

describe('Partial Delivery', () => {
  it('product cards: ordered / delivered before / on this delivery; not-accepted calculated; unit precision enforced', async () => {
    const user = userEvent.setup();
    serverWith();
    setup();
    await openSheet(user);
    await user.click(await screen.findByTestId('choose-partial'));
    const cards = screen.getAllByTestId('partial-card');
    expect(cards).toHaveLength(2);
    expect(within(cards[0]).getByText('On this delivery')).toBeInTheDocument();
    await user.type(screen.getByLabelText(/accepted now \(pcs\)/i), '2.5');
    expect(await screen.findByText(/pcs is counted in whole numbers/i)).toBeInTheDocument();
    await user.clear(screen.getByLabelText(/accepted now \(pcs\)/i));
    await user.type(screen.getByLabelText(/accepted now \(pcs\)/i), '3');
    await user.type(screen.getByLabelText(/accepted now \(kg\)/i), '1.255');
    expect(within(cards[0]).getByTestId('not-accepted')).toHaveTextContent('1 PCS');
    expect(within(cards[1]).getByTestId('not-accepted')).toHaveTextContent('1.245 KG');
    await user.clear(screen.getByLabelText(/accepted now \(kg\)/i));
    await user.type(screen.getByLabelText(/accepted now \(kg\)/i), '1.2555');
    expect(await screen.findByText(/at most 3 decimal places/i)).toBeInTheDocument();
    await user.clear(screen.getByLabelText(/accepted now \(kg\)/i));
    await user.type(screen.getByLabelText(/accepted now \(kg\)/i), '9');
    expect(await screen.findByText(/cannot be more than 2.5 kg/i)).toBeInTheDocument();
  });

  it('all accepted → guided to Full; none accepted → guided to Cancel; never submitted or switched silently', async () => {
    const user = userEvent.setup();
    serverWith();
    setup();
    await openSheet(user);
    await user.click(await screen.findByTestId('choose-partial'));
    await user.type(screen.getByLabelText(/accepted now \(pcs\)/i), '4');
    await user.type(screen.getByLabelText(/accepted now \(kg\)/i), '2.5');
    expect(screen.getByText(/everything was accepted/i)).toBeInTheDocument();
    await user.selectOptions(screen.getByLabelText(/why was part/i), 'CUSTOMER_REFUSED');
    expect(screen.getByRole('button', { name: /see amounts/i })).toBeDisabled();
    await user.clear(screen.getByLabelText(/accepted now \(pcs\)/i));
    await user.type(screen.getByLabelText(/accepted now \(pcs\)/i), '0');
    await user.clear(screen.getByLabelText(/accepted now \(kg\)/i));
    await user.type(screen.getByLabelText(/accepted now \(kg\)/i), '0');
    expect(screen.getByText(/nothing was accepted/i)).toBeInTheDocument();
    expect(screen.getByRole('button', { name: /see amounts/i })).toBeDisabled();
    expect(apiPost.mock.calls).toHaveLength(1); // only the opening quote
  });

  it('reason required (OTHER needs a note); server summary shows not-accepted value apart and the invoice balance unchanged; Back keeps entries', async () => {
    const user = userEvent.setup();
    serverWith();
    setup();
    await openSheet(user);
    await user.click(await screen.findByTestId('choose-partial'));
    await user.type(screen.getByLabelText(/accepted now \(pcs\)/i), '3');
    await user.type(screen.getByLabelText(/accepted now \(kg\)/i), '2');
    expect(screen.getByRole('button', { name: /see amounts/i })).toBeDisabled();
    await user.selectOptions(screen.getByLabelText(/why was part/i), 'OTHER');
    expect(screen.getByRole('button', { name: /see amounts/i })).toBeDisabled();
    await user.type(screen.getByLabelText(/note \(required for other\)/i), 'Shop had stock');
    await user.click(screen.getByRole('button', { name: /see amounts/i }));
    const summary = await screen.findByTestId('delivery-summary');
    expect(apiPost.mock.calls[1][1]).toEqual({ outcome: 'PARTIAL', items: [{ orderItemId: 'oi1', acceptedQty: '3' }, { orderItemId: 'oi2', acceptedQty: '2' }] });
    expect(within(summary).getByText(/not accepted this attempt \(goes back to the godown\)/i)).toBeInTheDocument();
    expect(within(summary).getByText(/it is not reduced here/i)).toBeInTheDocument();
    expect(within(summary).getByText('₹556.25')).toBeInTheDocument(); // invoice balance shown unchanged
    await user.click(screen.getByRole('button', { name: /^back$/i }));
    expect(screen.getByLabelText(/accepted now \(pcs\)/i)).toHaveValue('3');
    expect(screen.getByLabelText(/note \(required for other\)/i)).toHaveValue('Shop had stock');
  });

  it('confirm sends accepted + calculated not-accepted, the reason, and the chosen payment', async () => {
    const user = userEvent.setup();
    serverWith(() => completion({ status: 'OUT_FOR_DELIVERY', outcome: 'PARTIAL' }));
    setup();
    await openSheet(user);
    await user.click(await screen.findByTestId('choose-partial'));
    await user.type(screen.getByLabelText(/accepted now \(pcs\)/i), '3');
    await user.type(screen.getByLabelText(/accepted now \(kg\)/i), '2');
    await user.selectOptions(screen.getByLabelText(/why was part/i), 'CUSTOMER_REFUSED');
    await user.click(screen.getByRole('button', { name: /see amounts/i }));
    await screen.findByTestId('delivery-summary');
    await user.click(screen.getByRole('button', { name: /continue to proof/i }));
    await podExceptions(user);
    await user.click(screen.getByRole('button', { name: /continue to payment/i }));
    await user.click(screen.getByRole('radio', { name: /^upi/i }));
    expect(screen.getByText(/not checked with the bank/i)).toBeInTheDocument();
    await user.clear(screen.getByLabelText(/amount collected/i));
    await user.type(screen.getByLabelText(/amount collected/i), '200');
    expect(screen.getByText(/still due after this collection/i)).toBeInTheDocument();
    await user.click(screen.getByRole('button', { name: /review before saving/i }));
    await user.click(await screen.findByTestId('confirm-delivery'));
    await waitFor(() => expect(writes()).toHaveLength(1));
    expect(writes()[0][1]).toMatchObject({
      outcome: 'PARTIAL', reason: 'CUSTOMER_REFUSED',
      items: [{ orderItemId: 'oi1', acceptedQty: '3', unacceptedQty: '1' }, { orderItemId: 'oi2', acceptedQty: '2', unacceptedQty: '0.5' }],
      payment: { method: 'UPI', amount: '200' },
    });
  });
});

// -------------------------------------------------------------------------------------------------------- PAYMENT
describe('Payment step', () => {
  it('nothing due (already paid in advance) → only Balance can be chosen', async () => {
    const user = userEvent.setup();
    serverWith(undefined, { collectibleNow: 0, moneyRetained: 600, paymentsReceived: 600 });
    setup();
    await openSheet(user);
    await user.click(await screen.findByTestId('choose-full'));
    await user.click(await screen.findByRole('button', { name: /continue to proof/i }));
    await podExceptions(user);
    await user.click(screen.getByRole('button', { name: /continue to payment/i }));
    expect(screen.getByText(/nothing to collect now/i)).toBeInTheDocument();
    expect(screen.getByRole('radio', { name: /^cash/i })).toBeDisabled();
    expect(screen.getByRole('radio', { name: /^balance/i })).toHaveAttribute('aria-checked', 'true');
    expect(screen.getByRole('button', { name: /review before saving/i })).toBeEnabled();
  });

  it('overpayment is blocked; cheque needs number, bank and date', async () => {
    const user = userEvent.setup();
    serverWith();
    setup();
    await openSheet(user);
    await user.click(await screen.findByTestId('choose-full'));
    await user.click(await screen.findByRole('button', { name: /continue to proof/i }));
    await podExceptions(user);
    await user.click(screen.getByRole('button', { name: /continue to payment/i }));
    await user.click(screen.getByRole('radio', { name: /^cash/i }));
    await user.clear(screen.getByLabelText(/amount collected/i));
    await user.type(screen.getByLabelText(/amount collected/i), '556.26');
    expect(screen.getByText(/overpayment is not accepted/i)).toBeInTheDocument();
    expect(screen.getByRole('button', { name: /review before saving/i })).toBeDisabled();
    await user.click(screen.getByRole('radio', { name: /^cheque/i }));
    await user.clear(screen.getByLabelText(/amount collected/i));
    await user.type(screen.getByLabelText(/amount collected/i), '100');
    expect(screen.getByText(/enter the cheque number/i)).toBeInTheDocument();
    await user.type(screen.getByLabelText(/cheque number/i), '000123');
    expect(screen.getByText(/enter the bank name/i)).toBeInTheDocument();
    await user.type(screen.getByLabelText(/^bank/i), 'Synthetic Bank');
    expect(screen.getByText(/counts as paid only after the office marks this cheque cleared/i)).toBeInTheDocument();
    expect(screen.getByRole('button', { name: /review before saving/i })).toBeEnabled();
  });
});

// --------------------------------------------------------------------------------------------------------- CANCEL
describe('Cancel Delivery', () => {
  it('reason required; review says this attempt only; Confirm Cancel Delivery sends zero accepted and no payment', async () => {
    const user = userEvent.setup();
    serverWith(() => completion({ status: 'OUT_FOR_DELIVERY', eventType: 'FAILED', outcome: 'CANCELLED', collection: null }));
    setup();
    await openSheet(user);
    await user.click(await screen.findByTestId('choose-cancel'));
    expect(screen.getByText(/the order itself is not cancelled/i)).toBeInTheDocument();
    expect(screen.getByRole('button', { name: /review cancellation/i })).toBeDisabled();
    await user.selectOptions(screen.getByLabelText(/why is this delivery being cancelled/i), 'SHOP_CLOSED');
    await user.click(screen.getByRole('button', { name: /review cancellation/i }));
    expect(screen.getByText(/going back to the godown/i)).toBeInTheDocument();
    expect(screen.queryByRole('radio', { name: /^cash/i })).toBeNull();
    expect(writes()).toHaveLength(0);
    await user.click(screen.getByTestId('confirm-cancel'));
    await screen.findByTestId('delivery-done');
    expect(writes()[0][1]).toMatchObject({
      outcome: 'CANCELLED', reason: 'SHOP_CLOSED', payment: null,
      items: [{ orderItemId: 'oi1', acceptedQty: '0', unacceptedQty: '4' }, { orderItemId: 'oi2', acceptedQty: '0', unacceptedQty: '2.5' }],
    });
    expect(screen.getByText(/the order is not cancelled/i)).toBeInTheDocument();
  });

  it('Back from the cancel review keeps the reason and does not save', async () => {
    const user = userEvent.setup();
    serverWith();
    setup();
    await openSheet(user);
    await user.click(await screen.findByTestId('choose-cancel'));
    await user.selectOptions(screen.getByLabelText(/why is this delivery being cancelled/i), 'CUSTOMER_REFUSED');
    await user.click(screen.getByRole('button', { name: /review cancellation/i }));
    await user.click(screen.getByRole('button', { name: /^back$/i }));
    expect(screen.getByLabelText(/why is this delivery being cancelled/i)).toHaveValue('CUSTOMER_REFUSED');
    expect(writes()).toHaveLength(0);
  });
});

describe('Independence', () => {
  it('two orders at one stop each open their own screen for their own order', async () => {
    const user = userEvent.setup();
    serverWith();
    setup(plan([order(), order({ orderId: 'o2', orderNumber: 'SO/2' })]));
    const buttons = await screen.findAllByRole('button', { name: /^delivered$/i });
    await user.click(buttons[1]);
    await screen.findByTestId('delivery-sheet');
    expect(apiPost.mock.calls[0][0]).toBe('/driver/vehicle-plans/p1/orders/o2/delivery-quote');
  });
});

// ---------------------------------------------------------------------------------------------- UPI QR (P21)
async function toPayment(user: User, outcome: 'full' | 'partial' = 'full') {
  await openSheet(user);
  if (outcome === 'full') {
    await user.click(await screen.findByTestId('choose-full'));
  } else {
    await user.click(await screen.findByTestId('choose-partial'));
    await user.type(screen.getByLabelText(/accepted now \(pcs\)/i), '3');
    await user.type(screen.getByLabelText(/accepted now \(kg\)/i), '2');
    await user.selectOptions(screen.getByLabelText(/why was part/i), 'CUSTOMER_REFUSED');
    await user.click(screen.getByRole('button', { name: /see amounts/i }));
  }
  await user.click(await screen.findByRole('button', { name: /continue to proof/i }));
  await podExceptions(user);
  await user.click(screen.getByRole('button', { name: /continue to payment/i }));
}

describe('UPI payment QR and responsible person', () => {
  it('UPI shows the business payee, UPI ID and a QR for exactly the amount being collected — and follows edits', async () => {
    const user = userEvent.setup();
    serverWith();
    setup();
    await toPayment(user, 'partial');
    expect(screen.queryByTestId('upi-panel')).toBeNull(); // not a scanner, only shown for UPI
    await user.click(screen.getByRole('radio', { name: /^upi/i }));
    expect(screen.getByTestId('upi-payee')).toHaveTextContent('DUMMY Synthetic Distributors (test only)');
    expect(screen.getByTestId('upi-id')).toHaveValue('dummy-test-only-a@dummybank');
    expect(screen.getByTestId('upi-qr').getAttribute('data-upi-uri')).toBe('upi://pay?pa=dummy-test-only-a@dummybank&pn=DUMMY%20Synthetic%20Distributors%20(test%20only)&am=425.00&cu=INR&tn=SO%2F1');
    await user.clear(screen.getByLabelText(/amount collected/i));
    await user.type(screen.getByLabelText(/amount collected/i), '200');
    expect(screen.getByTestId('upi-qr').getAttribute('data-upi-uri')).toContain('&am=200.00&');
    expect(screen.getByTestId('upi-qr-amount')).toHaveTextContent('₹200.00');
    await user.clear(screen.getByLabelText(/amount collected/i));
    await user.type(screen.getByLabelText(/amount collected/i), '9999');
    expect(screen.queryByTestId('upi-qr')).toBeNull(); // never a QR for an amount that cannot be collected
    expect(screen.getByText(/enter a valid amount to show the qr code/i)).toBeInTheDocument();
    expect(writes()).toHaveLength(0); // showing the QR records nothing
  });

  it('missing business UPI details: clear message, no QR, other methods still usable', async () => {
    const user = userEvent.setup();
    upiConfig = { upiId: null, payeeName: null, configured: false };
    serverWith();
    setup();
    await toPayment(user);
    await user.click(screen.getByRole('radio', { name: /^upi/i }));
    expect(screen.getByTestId('upi-not-configured')).toHaveTextContent('Business UPI details are not configured—contact Admin');
    expect(screen.queryByTestId('upi-qr')).toBeNull();
    await user.click(screen.getByRole('radio', { name: /^cash/i }));
    expect(screen.getByRole('button', { name: /review before saving/i })).toBeEnabled();
  });

  it('responsible person: automatic and read-only on the payment step for every method, shown on review; never sent by the client', async () => {
    const user = userEvent.setup();
    serverWith(() => completion({ collection: { ...completion().collection, method: 'BALANCE', amount: 0, status: 'NO_COLLECTION', paymentId: null, responsiblePersonName: 'Ramesh Driver' } }));
    setup();
    await toPayment(user);
    for (const m of [/^upi/i, /^cash/i, /^cheque/i, /^balance/i]) {
      await user.click(screen.getByRole('radio', { name: m }));
      expect(screen.getByTestId('responsible-person')).toHaveTextContent('Payment responsible person: Ramesh Driver');
    }
    expect(screen.queryByRole('textbox', { name: /responsible/i })).toBeNull();
    await user.click(screen.getByRole('button', { name: /review before saving/i }));
    const review = await screen.findByTestId('delivery-review');
    expect(within(review).getByText('Payment responsible person')).toBeInTheDocument();
    expect(within(review).getByText('Ramesh Driver')).toBeInTheDocument();
    await user.click(screen.getByTestId('confirm-delivery'));
    await screen.findByTestId('delivery-done');
    const body = writes()[0][1] as Record<string, unknown>;
    expect(body.payment).toEqual({ method: 'BALANCE', amount: '0' });
    expect(JSON.stringify(body)).not.toMatch(/responsible|receivedBy|u-drv/i);
    expect(screen.getByTestId('delivery-done')).toHaveTextContent('Ramesh Driver');
  });
});
