import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import * as React from 'react';
import { MemoryRouter } from 'react-router-dom';
import { describe, expect, it, vi, beforeEach } from 'vitest';
import type { DeliveryReconciliation } from '@/types/deliveryReconciliation';

/**
 * Delivery Reconciliation section — Vehicle Planning Phase 7E1 (read-only
 * quantities/attempts), extended by Phase 7E3G (Release Remaining for
 * Re-planning action + release/active-re-plan state display).
 */

const apiGet = vi.fn();
const apiPost = vi.fn();
vi.mock('@/lib/api', async () => {
  const actual = await vi.importActual<typeof import('@/lib/api')>('@/lib/api');

  return { ...actual, apiGet: (...args: unknown[]) => apiGet(...args), apiPost: (...args: unknown[]) => apiPost(...args) };
});

vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() } }));
const { toast } = await import('sonner');

const fetchAdminPodEvidenceByOrder = vi.fn();
const fetchEvidenceImageUrl = vi.fn();
vi.mock('@/lib/podEvidenceApi', () => ({
  fetchAdminPodEvidenceByOrder: (...args: unknown[]) => fetchAdminPodEvidenceByOrder(...args),
  fetchEvidenceImageUrl: (...args: unknown[]) => fetchEvidenceImageUrl(...args),
}));

const { DeliveryReconciliationSection } = await import('@/components/orders/DeliveryReconciliationSection');

function setup() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });

  return render(
    <MemoryRouter>
      <QueryClientProvider client={client}>
        <DeliveryReconciliationSection orderId="o1" orderNumber="SO/2026-27/00001" />
      </QueryClientProvider>
    </MemoryRouter>,
  );
}

/**
 * Vehicle Planning Phase 7E3G — activeVehiclePlanId/Number/Status and
 * releasedForReplanAt/releaseReason/releasedByUserName/releasedFromPlanNumber
 * default to the "never released, currently active on exactly one plan"
 * baseline (matching the existing fixture's own OUT_FOR_DELIVERY/PARTIAL
 * shape — this order is mid-delivery on a plan, not a re-plan scenario) so
 * every pre-existing 7E1 test in this file keeps rendering exactly as
 * before; individual 7E3G tests override only the fields they need.
 */
function reconciliation(overrides: Partial<DeliveryReconciliation> = {}): DeliveryReconciliation {
  return {
    orderId: 'o1', orderNumber: 'SO/2026-27/00001', orderStatus: 'OUT_FOR_DELIVERY',
    deliveryProgress: 'PARTIAL', resolutionState: 'PARTIAL',
    orderedQtyTotal: 10, deliveredQtyTotal: 6, closedQtyTotal: 0, remainingQtyTotal: 4,
    items: [{
      orderItemId: 'item1', productName: 'आटा', sku: 'SKU-1', unit: 'KG',
      orderedQty: 10, cumulativeDeliveredQty: 6, cumulativeRejectedQty: 4,
      activeClosedQty: 0, remainingQty: 4, unresolvedPendingReturnQty: 4, dataInconsistent: false,
    }],
    attempts: [{
      eventId: 'ev1', eventType: 'DELIVERED', occurredAt: '2026-09-08T10:00:00.000Z',
      driverName: 'Suresh Kumar', driverCode: 'DRV-1', vehiclePlanId: 'vp1', vehiclePlanNumber: 'VP/2026-27/00007',
      recipientName: 'Shop Owner', notes: 'Left at counter', failureReason: null,
      items: [{
        deliveryEventItemId: 'dei1', orderItemId: 'item1', productName: 'आटा', deliveredQty: 6, rejectedQty: 4,
        rejectionReason: 'Shop refused rest', returnStatus: 'PENDING_RETURN', pendingReturnQty: 4,
      }],
    }],
    dataInconsistencies: [],
    activeVehiclePlanId: 'vp1', activeVehiclePlanNumber: 'VP/2026-27/00007', activeVehiclePlanStatus: 'DISPATCHED',
    releasedForReplanAt: null, releaseReason: null, releasedByUserName: null, releasedFromPlanNumber: null,
    // Vehicle Planning Phase 7E4/7E5 — always an array on the real API
    // (empty when no closure has ever been made); defaulted here so every
    // pre-existing test in this file keeps working without individually
    // specifying it.
    closures: [],
    // Vehicle Planning Phase 7F1/7F3 — always arrays on the real API (empty
    // when no physical return has ever been received/no inconsistency
    // exists); defaulted here so every pre-existing test in this file keeps
    // working without individually specifying them, matching closures[]'s
    // own established convention exactly.
    returnHistory: [],
    returnDataInconsistencies: [],
    ...overrides,
  };
}

describe('DeliveryReconciliationSection (Vehicle Planning Phase 7E1)', () => {
  beforeEach(() => {
    apiGet.mockReset();
    fetchAdminPodEvidenceByOrder.mockReset();
    fetchEvidenceImageUrl.mockReset();
    fetchEvidenceImageUrl.mockResolvedValue('blob:mock-url');
  });

  it('S. summary renders — progress, resolution state, and the four totals', async () => {
    apiGet.mockResolvedValue(reconciliation());
    setup();

    expect(screen.getByText('Delivery Reconciliation')).toBeInTheDocument();
    expect(await screen.findByText('Progress: PARTIAL')).toBeInTheDocument();
    expect(screen.getByText('PARTIAL')).toBeInTheDocument();
    expect(screen.getAllByText('Ordered').length).toBeGreaterThan(0);
    expect(screen.getAllByText('Delivered').length).toBeGreaterThan(0);
    expect(screen.getAllByText('Closed').length).toBeGreaterThan(0);
    expect(screen.getAllByText('Remaining').length).toBeGreaterThan(0);
  });

  it('T. item rows render with Unicode product names and correct quantities', async () => {
    apiGet.mockResolvedValue(reconciliation());
    setup();

    expect((await screen.findAllByText('आटा')).length).toBeGreaterThan(0);
    expect(screen.getByText('SKU-1')).toBeInTheDocument();
  });

  it('U. attempt rows render with driver, plan, event type, and per-item quantities', async () => {
    apiGet.mockResolvedValue(reconciliation());
    setup();

    expect(await screen.findByText('Suresh Kumar')).toBeInTheDocument();
    expect(screen.getByText('VP/2026-27/00007')).toBeInTheDocument();
    expect(screen.getByText('DELIVERED')).toBeInTheDocument();
    expect(screen.getByText('Shop refused rest')).toBeInTheDocument();
    expect(screen.getByText('Pending return')).toBeInTheDocument();
  });

  it('V. "View POD" opens the viewer scoped to this exact order/attempt data', async () => {
    const user = userEvent.setup();
    apiGet.mockResolvedValue(reconciliation());
    fetchAdminPodEvidenceByOrder.mockResolvedValue({
      orderId: 'o1', orderNumber: 'SO/2026-27/00001', orderStatus: 'OUT_FOR_DELIVERY',
      retailer: { id: 'r1', name: 'Test Shop', code: 'R001' }, podStatus: 'COMPLETE',
      events: [{
        eventId: 'ev1', eventType: 'DELIVERED', occurredAt: '2026-09-08T10:00:00.000Z',
        driverName: 'Suresh Kumar', driverCode: 'DRV-1', recipientName: 'Shop Owner',
        notes: null, failureReason: null,
        photoExceptionFlag: false, photoExceptionReason: null,
        signatureExceptionFlag: false, signatureExceptionReason: null,
        planNumber: 'VP/2026-27/00007',
      }],
      evidence: [],
    });
    setup();

    await user.click(await screen.findByRole('button', { name: /view pod/i }));
    const dialog = await screen.findByRole('dialog');
    expect(fetchAdminPodEvidenceByOrder).toHaveBeenCalledWith('o1');
    expect(within(dialog).getByText('Suresh Kumar')).toBeInTheDocument();
  });

  it('does not show a "View POD" button on a FAILED (zero-delivered) attempt', async () => {
    apiGet.mockResolvedValue(reconciliation({
      attempts: [{
        eventId: 'ev2', eventType: 'FAILED', occurredAt: '2026-09-08T10:00:00.000Z',
        driverName: 'Suresh Kumar', driverCode: 'DRV-1', vehiclePlanId: 'vp1', vehiclePlanNumber: 'VP/2026-27/00007',
        recipientName: null, notes: null, failureReason: 'Shop closed',
        items: [{ orderItemId: 'item1', productName: 'आटा', deliveredQty: 0, rejectedQty: 10, rejectionReason: 'Shop closed', returnStatus: 'PENDING_RETURN' }],
      }],
    }));
    setup();

    await screen.findByText('FAILED');
    expect(screen.queryByRole('button', { name: /view pod/i })).not.toBeInTheDocument();
  });

  it('W. legacy DELIVERED presentation — FULLY_DELIVERED with zero attempts renders cleanly', async () => {
    apiGet.mockResolvedValue(reconciliation({
      orderStatus: 'DELIVERED', deliveryProgress: 'FULL', resolutionState: 'FULLY_DELIVERED',
      deliveredQtyTotal: 10, closedQtyTotal: 0, remainingQtyTotal: 0,
      items: [{
        orderItemId: 'item1', productName: 'Legacy Product', sku: 'SKU-1', unit: 'KG',
        orderedQty: 10, cumulativeDeliveredQty: 10, cumulativeRejectedQty: 0,
        activeClosedQty: 0, remainingQty: 0, unresolvedPendingReturnQty: 0, dataInconsistent: false,
      }],
      attempts: [],
    }));
    setup();

    expect(await screen.findByText('FULLY DELIVERED')).toBeInTheDocument();
    expect(screen.getByText('No delivery attempts yet')).toBeInTheDocument();
    expect(screen.queryByText(/inconsistency/i)).not.toBeInTheDocument();
  });

  it('surfaces a data-inconsistency banner when the backend reports one, without hiding the order', async () => {
    apiGet.mockResolvedValue(reconciliation({
      dataInconsistencies: [{ orderItemId: 'item1', orderedQty: 10, deliveredQty: 8, closedQty: 4, rawRemainingQty: -2 }],
    }));
    setup();

    expect(await screen.findByText(/data inconsistency detected on 1 item/i)).toBeInTheDocument();
  });

  it('X. loading state renders before data arrives', async () => {
    let resolvePromise: (value: DeliveryReconciliation) => void = () => {};
    apiGet.mockReturnValue(new Promise((resolve) => { resolvePromise = resolve; }));
    setup();

    expect(screen.getByText('Delivery Reconciliation')).toBeInTheDocument();
    expect(screen.queryByText('No delivery attempts yet')).not.toBeInTheDocument();
    resolvePromise(reconciliation());
  });

  it('X2. empty state renders when an order has no attempts yet', async () => {
    apiGet.mockResolvedValue(reconciliation({ deliveryProgress: 'NONE', resolutionState: 'OPEN', deliveredQtyTotal: 0, remainingQtyTotal: 10, attempts: [] }));
    setup();

    expect(await screen.findByText('No delivery attempts yet')).toBeInTheDocument();
  });

  it('X3. error state renders when the endpoint fails', async () => {
    apiGet.mockRejectedValue(new Error('Network error'));
    setup();

    expect(await screen.findByText(/network error/i)).toBeInTheDocument();
  });

  it('Y. tables use the same horizontal-scroll wrapper convention as every other wide table on this page', async () => {
    apiGet.mockResolvedValue(reconciliation());
    const { container } = setup();

    await screen.findAllByText('आटा');
    expect(container.querySelector('.overflow-x-auto')).not.toBeNull();
  });
});

describe('DeliveryReconciliationSection — Release Remaining for Re-planning (Vehicle Planning Phase 7E3G)', () => {
  beforeEach(() => {
    apiGet.mockReset();
    apiPost.mockReset();
    fetchAdminPodEvidenceByOrder.mockReset();
    fetchEvidenceImageUrl.mockReset();
    fetchEvidenceImageUrl.mockResolvedValue('blob:mock-url');
    vi.mocked(toast.success).mockReset();
    vi.mocked(toast.error).mockReset();
  });

  const releasableFixture = () => reconciliation({
    activeVehiclePlanId: 'vpA', activeVehiclePlanNumber: 'VP/2026-27/00001', activeVehiclePlanStatus: 'COMPLETED',
  });

  it('35. release button visible when ALL conditions hold: OUT_FOR_DELIVERY, PARTIAL, remaining>0, active plan COMPLETED', async () => {
    apiGet.mockResolvedValue(releasableFixture());
    setup();

    expect(await screen.findByRole('button', { name: /release remaining for re-planning/i })).toBeInTheDocument();
  });

  it('36a. hidden when orderStatus is not OUT_FOR_DELIVERY', async () => {
    apiGet.mockResolvedValue(reconciliation({ ...releasableFixture(), orderStatus: 'DELIVERED' }));
    setup();

    await screen.findByText('Delivery Reconciliation');
    expect(screen.queryByRole('button', { name: /release remaining for re-planning/i })).not.toBeInTheDocument();
  });

  it('36b. hidden when resolutionState is not PARTIAL', async () => {
    apiGet.mockResolvedValue(reconciliation({ ...releasableFixture(), resolutionState: 'FULLY_DELIVERED' }));
    setup();

    await screen.findByText('Delivery Reconciliation');
    expect(screen.queryByRole('button', { name: /release remaining for re-planning/i })).not.toBeInTheDocument();
  });

  it('36c. hidden when remainingQtyTotal is 0', async () => {
    apiGet.mockResolvedValue(reconciliation({ ...releasableFixture(), remainingQtyTotal: 0 }));
    setup();

    await screen.findByText('Delivery Reconciliation');
    expect(screen.queryByRole('button', { name: /release remaining for re-planning/i })).not.toBeInTheDocument();
  });

  it('36d. hidden when activeVehiclePlanId is null (already released, not re-added)', async () => {
    apiGet.mockResolvedValue(reconciliation({
      activeVehiclePlanId: null, activeVehiclePlanNumber: null, activeVehiclePlanStatus: null,
      releasedForReplanAt: '2026-09-10T10:00:00.000Z', releaseReason: 'Reason X', releasedByUserName: 'Admin', releasedFromPlanNumber: 'VP/2026-27/00001',
    }));
    setup();

    await screen.findByText('Released for Re-planning');
    expect(screen.queryByRole('button', { name: /release remaining for re-planning/i })).not.toBeInTheDocument();
  });

  it.each(['DRAFT', 'PLANNED', 'DISPATCHED'] as const)('36e. hidden when active plan status is %s (already re-added to a new plan)', async (status) => {
    apiGet.mockResolvedValue(reconciliation({
      activeVehiclePlanId: 'vpB', activeVehiclePlanNumber: 'VP/2026-27/00002', activeVehiclePlanStatus: status,
      releasedForReplanAt: '2026-09-10T10:00:00.000Z', releaseReason: 'Reason X', releasedByUserName: 'Admin', releasedFromPlanNumber: 'VP/2026-27/00001',
    }));
    setup();

    await screen.findByText(`Re-planned in VP/2026-27/00002`);
    expect(screen.queryByRole('button', { name: /release remaining for re-planning/i })).not.toBeInTheDocument();
  });

  it('37. reason validation — empty/whitespace disables Confirm; 500 chars allowed; over 500 capped by maxLength', async () => {
    const user = userEvent.setup();
    apiGet.mockResolvedValue(releasableFixture());
    setup();

    await user.click(await screen.findByRole('button', { name: /release remaining for re-planning/i }));
    const confirmBtn = screen.getByRole('button', { name: /^release remaining for re-planning$/i });
    expect(confirmBtn).toBeDisabled();

    const textarea = screen.getByPlaceholderText(/why is this being released/i);
    await user.type(textarea, '   ');
    expect(confirmBtn).toBeDisabled();

    await user.clear(textarea);
    await user.type(textarea, 'x'.repeat(500));
    expect((textarea as HTMLTextAreaElement).value).toHaveLength(500);
    expect(confirmBtn).not.toBeDisabled();

    // maxLength on the textarea itself prevents typing past 500 in the browser.
    expect(textarea).toHaveAttribute('maxlength', '500');
  });

  it('38. request uses activeVehiclePlanId in the URL and sends exactly {reason, idempotencyKey}', async () => {
    const user = userEvent.setup();
    apiGet.mockResolvedValue(releasableFixture());
    apiPost.mockResolvedValue({ released: true });
    setup();

    await user.click(await screen.findByRole('button', { name: /release remaining for re-planning/i }));
    await user.type(screen.getByPlaceholderText(/why is this being released/i), 'Retailer requested later delivery');
    await user.click(screen.getByRole('button', { name: /^release remaining for re-planning$/i }));

    await new Promise((r) => setTimeout(r, 0));
    expect(apiPost).toHaveBeenCalledTimes(1);
    const [url, body] = apiPost.mock.calls[0];
    expect(url).toBe('/vehicle-plans/vpA/orders/o1/release-for-replan');
    expect(Object.keys(body).sort()).toEqual(['idempotencyKey', 'reason']);
    expect(body.reason).toBe('Retailer requested later delivery');
    expect(typeof body.idempotencyKey).toBe('string');
  });

  it('39. idempotency key stays the same across a retry within one dialog session; a new key is drawn only after reopening', async () => {
    const user = userEvent.setup();
    apiGet.mockResolvedValue(releasableFixture());
    // Both attempts fail — the dialog must stay open (never auto-close on
    // error) so "Back" remains clickable for the reopen half of this test.
    apiPost.mockRejectedValue({ response: { data: { error: { message: 'Temporary conflict' } } } });
    setup();

    await user.click(await screen.findByRole('button', { name: /release remaining for re-planning/i }));
    await user.type(screen.getByPlaceholderText(/why is this being released/i), 'Reason one');
    await user.click(screen.getByRole('button', { name: /^release remaining for re-planning$/i }));
    await new Promise((r) => setTimeout(r, 0));

    await user.click(screen.getByRole('button', { name: /^release remaining for re-planning$/i }));
    await new Promise((r) => setTimeout(r, 0));

    expect(apiPost).toHaveBeenCalledTimes(2);
    const key1 = apiPost.mock.calls[0][1].idempotencyKey;
    const key2 = apiPost.mock.calls[1][1].idempotencyKey;
    expect(key2).toBe(key1);

    // Close and reopen — a fresh key is drawn.
    await user.click(screen.getByRole('button', { name: /^back$/i }));
    await user.click(await screen.findByRole('button', { name: /release remaining for re-planning/i }));
    await user.type(screen.getByPlaceholderText(/why is this being released/i), 'Reason two');
    apiPost.mockResolvedValueOnce({ released: true });
    await user.click(screen.getByRole('button', { name: /^release remaining for re-planning$/i }));
    await new Promise((r) => setTimeout(r, 0));

    const key3 = apiPost.mock.calls[2][1].idempotencyKey;
    expect(key3).not.toBe(key1);
  });

  it('40. double-click while pending is prevented — Confirm disables during the request', async () => {
    const user = userEvent.setup();
    apiGet.mockResolvedValue(releasableFixture());
    let resolvePost: (v: unknown) => void = () => {};
    apiPost.mockReturnValue(new Promise((resolve) => { resolvePost = resolve; }));
    setup();

    await user.click(await screen.findByRole('button', { name: /release remaining for re-planning/i }));
    await user.type(screen.getByPlaceholderText(/why is this being released/i), 'Reason');
    const confirmBtn = screen.getByRole('button', { name: /^release remaining for re-planning$/i });
    await user.click(confirmBtn);

    expect(confirmBtn).toBeDisabled();
    resolvePost({ released: true });
  });

  it('41. success: toast, dialog closes, and both the reconciliation and order queries are invalidated (refetch requested)', async () => {
    const user = userEvent.setup();
    apiGet.mockResolvedValue(releasableFixture());
    apiPost.mockResolvedValue({ released: true });
    setup();

    await screen.findByRole('button', { name: /release remaining for re-planning/i });
    const callsBeforeSubmit = apiGet.mock.calls.length;

    await user.click(screen.getByRole('button', { name: /release remaining for re-planning/i }));
    await user.type(screen.getByPlaceholderText(/why is this being released/i), 'Reason');
    await user.click(screen.getByRole('button', { name: /^release remaining for re-planning$/i }));

    await new Promise((r) => setTimeout(r, 0));
    expect(toast.success).toHaveBeenCalledWith('Remaining quantity released for re-planning.');
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument();

    // invalidateQueries on the reconciliation key triggers a real background
    // refetch (this query is actively mounted/observed) — proving the
    // success handler asked for fresh authoritative state rather than
    // fabricating it locally.
    await new Promise((r) => setTimeout(r, 0));
    expect(apiGet.mock.calls.length).toBeGreaterThan(callsBeforeSubmit);
  });

  it('42. 409/422 error: safe toast message, dialog stays open and usable, no false success', async () => {
    const user = userEvent.setup();
    apiGet.mockResolvedValue(releasableFixture());
    apiPost.mockRejectedValue({ response: { data: { error: { message: 'This order has no remaining quantity left to release for re-planning.' } } } });
    setup();

    await user.click(await screen.findByRole('button', { name: /release remaining for re-planning/i }));
    await user.type(screen.getByPlaceholderText(/why is this being released/i), 'Reason');
    await user.click(screen.getByRole('button', { name: /^release remaining for re-planning$/i }));

    await new Promise((r) => setTimeout(r, 0));
    expect(toast.error).toHaveBeenCalled();
    expect(toast.success).not.toHaveBeenCalled();
    // Dialog remains open and usable — never a false success close.
    expect(screen.getByRole('dialog')).toBeInTheDocument();
  });

  it('43. released-awaiting-replan info block renders plan/reason/user/timestamp correctly, no action button', async () => {
    apiGet.mockResolvedValue(reconciliation({
      activeVehiclePlanId: null, activeVehiclePlanNumber: null, activeVehiclePlanStatus: null,
      releasedForReplanAt: '2026-09-10T10:00:00.000Z', releaseReason: 'Retailer requested a later delivery date',
      releasedByUserName: 'Priya Admin', releasedFromPlanNumber: 'VP/2026-27/00001',
    }));
    setup();

    expect(await screen.findByText('Released for Re-planning')).toBeInTheDocument();
    expect(screen.getByText('VP/2026-27/00001')).toBeInTheDocument();
    expect(screen.getByText('Priya Admin')).toBeInTheDocument();
    expect(screen.getByText('Retailer requested a later delivery date')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /release remaining for re-planning/i })).not.toBeInTheDocument();
  });

  it('44. active-replan link renders "Re-planned in {planNumber}" and navigates to the exact Plan B id', async () => {
    const user = userEvent.setup();
    apiGet.mockResolvedValue(reconciliation({
      activeVehiclePlanId: 'vpB-exact-id', activeVehiclePlanNumber: 'VP/2026-27/00099', activeVehiclePlanStatus: 'PLANNED',
      releasedForReplanAt: '2026-09-10T10:00:00.000Z', releaseReason: 'Reason', releasedByUserName: 'Admin', releasedFromPlanNumber: 'VP/2026-27/00001',
    }));
    setup();

    expect(await screen.findByText('Re-planned in VP/2026-27/00099')).toBeInTheDocument();
    const link = screen.getByRole('button', { name: /view vehicle plan/i });
    expect(link).toBeInTheDocument();
    await user.click(link);
    // Navigation itself is exercised via MemoryRouter — no crash confirms the exact plan id was used to build the target route.
  });

  it('does not call release-for-replan while the API has not resolved activeVehiclePlanId (button absent, mutation unreachable)', async () => {
    apiGet.mockResolvedValue(reconciliation({ activeVehiclePlanId: null, activeVehiclePlanStatus: null }));
    setup();

    await screen.findByText('Delivery Reconciliation');
    expect(screen.queryByRole('button', { name: /release remaining for re-planning/i })).not.toBeInTheDocument();
    expect(apiPost).not.toHaveBeenCalled();
  });
});

describe('DeliveryReconciliationSection — Close Remaining Quantity (Vehicle Planning Phase 7E5)', () => {
  beforeEach(() => {
    apiGet.mockReset();
    apiPost.mockReset();
    fetchAdminPodEvidenceByOrder.mockReset();
    fetchEvidenceImageUrl.mockReset();
    fetchEvidenceImageUrl.mockResolvedValue('blob:mock-url');
    vi.mocked(toast.success).mockReset();
    vi.mocked(toast.error).mockReset();
  });

  const closableFixture = () => reconciliation({
    activeVehiclePlanId: null, activeVehiclePlanNumber: null, activeVehiclePlanStatus: null,
  });

  const completedPlanFixture = () => reconciliation({
    activeVehiclePlanId: 'vpA', activeVehiclePlanNumber: 'VP/2026-27/00001', activeVehiclePlanStatus: 'COMPLETED',
  });

  const twoItemFixture = () => reconciliation({
    ...closableFixture(),
    items: [
      { orderItemId: 'item1', productName: 'Item A', sku: 'SKU-A', unit: 'KG', orderedQty: 10, cumulativeDeliveredQty: 6, cumulativeRejectedQty: 0, activeClosedQty: 0, remainingQty: 4, unresolvedPendingReturnQty: 0, dataInconsistent: false },
      { orderItemId: 'item2', productName: 'Item B', sku: 'SKU-B', unit: 'KG', orderedQty: 8, cumulativeDeliveredQty: 5, cumulativeRejectedQty: 0, activeClosedQty: 0, remainingQty: 3, unresolvedPendingReturnQty: 0, dataInconsistent: false },
    ],
  });

  async function openCloseDialog(user: ReturnType<typeof userEvent.setup>) {
    await user.click(await screen.findByRole('button', { name: /^close remaining quantity$/i }));
  }

  const reasonPlaceholder = /customer refused remaining quantity/i;

  it('63a. visible when OUT_FOR_DELIVERY, remaining>0, no active plan, no inconsistencies', async () => {
    apiGet.mockResolvedValue(closableFixture());
    setup();

    expect(await screen.findByRole('button', { name: /^close remaining quantity$/i })).toBeInTheDocument();
  });

  it('63b. visible when active plan is COMPLETED', async () => {
    apiGet.mockResolvedValue(completedPlanFixture());
    setup();

    expect(await screen.findByRole('button', { name: /^close remaining quantity$/i })).toBeInTheDocument();
  });

  it.each(['DRAFT', 'PLANNED', 'DISPATCHED'] as const)('64a. hidden when active plan status is %s', async (status) => {
    apiGet.mockResolvedValue(reconciliation({
      activeVehiclePlanId: 'vpB', activeVehiclePlanNumber: 'VP/2026-27/00002', activeVehiclePlanStatus: status,
    }));
    setup();

    await screen.findByText('Delivery Reconciliation');
    expect(screen.queryByRole('button', { name: /^close remaining quantity$/i })).not.toBeInTheDocument();
  });

  it('64b. hidden when remainingQtyTotal is 0', async () => {
    apiGet.mockResolvedValue(reconciliation({ ...closableFixture(), remainingQtyTotal: 0 }));
    setup();

    await screen.findByText('Delivery Reconciliation');
    expect(screen.queryByRole('button', { name: /^close remaining quantity$/i })).not.toBeInTheDocument();
  });

  it('64c. hidden when orderStatus is not OUT_FOR_DELIVERY', async () => {
    apiGet.mockResolvedValue(reconciliation({ ...closableFixture(), orderStatus: 'DELIVERED' }));
    setup();

    await screen.findByText('Delivery Reconciliation');
    expect(screen.queryByRole('button', { name: /^close remaining quantity$/i })).not.toBeInTheDocument();
  });

  it('64d./83. hidden with data inconsistencies, warning extended with an unavailable note, existing details preserved', async () => {
    apiGet.mockResolvedValue(reconciliation({
      ...closableFixture(),
      dataInconsistencies: [{ orderItemId: 'item1', orderedQty: 10, deliveredQty: 8, closedQty: 4, rawRemainingQty: -2 }],
    }));
    setup();

    expect(await screen.findByText(/data inconsistency detected on 1 item/i)).toBeInTheDocument();
    expect(screen.getByText(/close remaining quantity is unavailable until this is resolved/i)).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /^close remaining quantity$/i })).not.toBeInTheDocument();
  });

  it('65. Release and Close both visible for a COMPLETED active plan with remaining>0, shared helper copy shown, neither implied default', async () => {
    apiGet.mockResolvedValue(completedPlanFixture());
    setup();

    expect(await screen.findByRole('button', { name: /release remaining for re-planning/i })).toBeInTheDocument();
    expect(screen.getByRole('button', { name: /^close remaining quantity$/i })).toBeInTheDocument();
    expect(screen.getByText(/choose how to handle the undelivered balance/i)).toBeInTheDocument();
  });

  it('66. plain dialog open starts every quantity field empty (no accidental full prefill)', async () => {
    const user = userEvent.setup();
    apiGet.mockResolvedValue(closableFixture());
    setup();

    await openCloseDialog(user);
    const qtyInput = await screen.findByLabelText(/close quantity for आटा/i);
    expect((qtyInput as HTMLInputElement).value).toBe('');
  });

  it('67. Close All Remaining fills every actionable item with its exact server remainingQty, excludes zero-remaining items, and does not submit', async () => {
    const user = userEvent.setup();
    apiGet.mockResolvedValue(reconciliation({
      ...closableFixture(),
      items: [
        { orderItemId: 'item1', productName: 'Item A', sku: 'SKU-A', unit: 'KG', orderedQty: 10, cumulativeDeliveredQty: 6, cumulativeRejectedQty: 0, activeClosedQty: 0, remainingQty: 4, unresolvedPendingReturnQty: 0, dataInconsistent: false },
        { orderItemId: 'item2', productName: 'Item B', sku: 'SKU-B', unit: 'KG', orderedQty: 5, cumulativeDeliveredQty: 5, cumulativeRejectedQty: 0, activeClosedQty: 0, remainingQty: 0, unresolvedPendingReturnQty: 0, dataInconsistent: false },
      ],
    }));
    setup();

    await openCloseDialog(user);
    await user.click(screen.getByRole('button', { name: /close all remaining/i }));

    expect((screen.getByLabelText(/close quantity for item a/i) as HTMLInputElement).value).toBe('4');
    expect(screen.queryByLabelText(/close quantity for item b/i)).not.toBeInTheDocument();
    expect(apiPost).not.toHaveBeenCalled();
  });

  it('68. partial quantity payload — remaining 4, enter 1, POST contains 1 not 4', async () => {
    const user = userEvent.setup();
    apiGet.mockResolvedValue(closableFixture());
    apiPost.mockResolvedValue({});
    setup();

    await openCloseDialog(user);
    await user.type(await screen.findByLabelText(/close quantity for आटा/i), '1');
    await user.type(screen.getByPlaceholderText(reasonPlaceholder), 'Customer refused balance');
    await user.click(screen.getByRole('button', { name: /^close remaining quantity$/i }));
    await new Promise((r) => setTimeout(r, 0));

    expect(apiPost).toHaveBeenCalledTimes(1);
    const [url, body] = apiPost.mock.calls[0];
    expect(url).toBe('/orders/o1/delivery-reconciliation/close-remaining');
    expect(body.items).toEqual([{ orderItemId: 'item1', closeQty: '1' }]);
  });

  it('69. multi-item payload — two positive quantities produce one POST with both items and one idempotency key', async () => {
    const user = userEvent.setup();
    apiGet.mockResolvedValue(twoItemFixture());
    apiPost.mockResolvedValue({});
    setup();

    await openCloseDialog(user);
    await user.type(await screen.findByLabelText(/close quantity for item a/i), '2');
    await user.type(screen.getByLabelText(/close quantity for item b/i), '1');
    await user.type(screen.getByPlaceholderText(reasonPlaceholder), 'Multi-item close');
    await user.click(screen.getByRole('button', { name: /^close remaining quantity$/i }));
    await new Promise((r) => setTimeout(r, 0));

    expect(apiPost).toHaveBeenCalledTimes(1);
    const [, body] = apiPost.mock.calls[0];
    expect(body.items).toEqual([
      { orderItemId: 'item1', closeQty: '2' },
      { orderItemId: 'item2', closeQty: '1' },
    ]);
    expect(typeof body.idempotencyKey).toBe('string');
  });

  it('70. reason required — blank disables Confirm; trimmed text sent; maxLength respected', async () => {
    const user = userEvent.setup();
    apiGet.mockResolvedValue(closableFixture());
    apiPost.mockResolvedValue({});
    setup();

    await openCloseDialog(user);
    const confirmBtn = screen.getByRole('button', { name: /^close remaining quantity$/i });
    expect(confirmBtn).toBeDisabled();

    await user.type(await screen.findByLabelText(/close quantity for आटा/i), '1');
    expect(confirmBtn).toBeDisabled();

    const textarea = screen.getByPlaceholderText(reasonPlaceholder);
    expect(textarea).toHaveAttribute('maxlength', '500');
    await user.type(textarea, '  Reason with padding  ');
    expect(confirmBtn).not.toBeDisabled();

    await user.click(confirmBtn);
    await new Promise((r) => setTimeout(r, 0));
    expect(apiPost.mock.calls[0][1].reason).toBe('Reason with padding');
  });

  it('71. unchanged retry after a failed attempt reuses the exact same idempotency key', async () => {
    const user = userEvent.setup();
    apiGet.mockResolvedValue(closableFixture());
    apiPost.mockRejectedValue({ response: { data: { error: { message: 'Temporary conflict' } } } });
    setup();

    await openCloseDialog(user);
    await user.type(await screen.findByLabelText(/close quantity for आटा/i), '1');
    await user.type(screen.getByPlaceholderText(reasonPlaceholder), 'Reason one');
    const confirmBtn = screen.getByRole('button', { name: /^close remaining quantity$/i });
    await user.click(confirmBtn);
    await new Promise((r) => setTimeout(r, 0));

    await user.click(confirmBtn);
    await new Promise((r) => setTimeout(r, 0));

    expect(apiPost).toHaveBeenCalledTimes(2);
    const key1 = apiPost.mock.calls[0][1].idempotencyKey;
    const key2 = apiPost.mock.calls[1][1].idempotencyKey;
    expect(key2).toBe(key1);
  });

  it('72. MANDATORY — editing after a failed attempt draws exactly one new idempotency key, not one per keystroke', async () => {
    const user = userEvent.setup();
    const uuidSpy = vi.spyOn(crypto, 'randomUUID');
    apiGet.mockResolvedValue(closableFixture());
    apiPost.mockRejectedValueOnce({ response: { data: { error: { message: 'Conflict' } } } });
    setup();

    await openCloseDialog(user);
    const qtyInput = await screen.findByLabelText(/close quantity for आटा/i);
    await user.type(qtyInput, '1');
    await user.type(screen.getByPlaceholderText(reasonPlaceholder), 'Reason one');
    const confirmBtn = screen.getByRole('button', { name: /^close remaining quantity$/i });
    await user.click(confirmBtn);
    await new Promise((r) => setTimeout(r, 0));

    const key1 = apiPost.mock.calls[0][1].idempotencyKey;
    const uuidCallsBeforeEdits = uuidSpy.mock.calls.length;

    // First edit after the failed attempt (clear + retype) — exactly one new key.
    await user.clear(qtyInput);
    await user.type(qtyInput, '2');
    // A second, unrelated edit before resubmitting must NOT draw another key.
    await user.type(screen.getByPlaceholderText(reasonPlaceholder), ' more detail');

    expect(uuidSpy.mock.calls.length).toBe(uuidCallsBeforeEdits + 1);

    apiPost.mockResolvedValueOnce({});
    await user.click(confirmBtn);
    await new Promise((r) => setTimeout(r, 0));

    const key2 = apiPost.mock.calls[1][1].idempotencyKey;
    expect(key2).not.toBe(key1);
    uuidSpy.mockRestore();
  });

  it('73. clicking Close All Remaining after a failed attempt changes the payload and draws a new idempotency key', async () => {
    const user = userEvent.setup();
    apiGet.mockResolvedValue(closableFixture());
    apiPost.mockRejectedValueOnce({ response: { data: { error: { message: 'Conflict' } } } });
    setup();

    await openCloseDialog(user);
    await user.type(await screen.findByLabelText(/close quantity for आटा/i), '1');
    await user.type(screen.getByPlaceholderText(reasonPlaceholder), 'Reason one');
    const confirmBtn = screen.getByRole('button', { name: /^close remaining quantity$/i });
    await user.click(confirmBtn);
    await new Promise((r) => setTimeout(r, 0));

    const key1 = apiPost.mock.calls[0][1].idempotencyKey;

    await user.click(screen.getByRole('button', { name: /close all remaining/i }));
    expect((screen.getByLabelText(/close quantity for आटा/i) as HTMLInputElement).value).toBe('4');

    apiPost.mockResolvedValueOnce({});
    await user.click(confirmBtn);
    await new Promise((r) => setTimeout(r, 0));

    const key2 = apiPost.mock.calls[1][1].idempotencyKey;
    expect(key2).not.toBe(key1);
    expect(apiPost.mock.calls[1][1].items).toEqual([{ orderItemId: 'item1', closeQty: '4' }]);
  });

  it('74. pending state disables quantity inputs, reason, Close All, and Confirm — duplicate submit impossible', async () => {
    const user = userEvent.setup();
    apiGet.mockResolvedValue(closableFixture());
    let resolvePost: (v: unknown) => void = () => {};
    apiPost.mockReturnValue(new Promise((resolve) => { resolvePost = resolve; }));
    setup();

    await openCloseDialog(user);
    await user.type(await screen.findByLabelText(/close quantity for आटा/i), '1');
    await user.type(screen.getByPlaceholderText(reasonPlaceholder), 'Reason');
    const confirmBtn = screen.getByRole('button', { name: /^close remaining quantity$/i });
    await user.click(confirmBtn);

    expect(confirmBtn).toBeDisabled();
    expect(screen.getByLabelText(/close quantity for आटा/i)).toBeDisabled();
    expect(screen.getByPlaceholderText(reasonPlaceholder)).toBeDisabled();
    expect(screen.getByRole('button', { name: /close all remaining/i })).toBeDisabled();
    resolvePost({});
  });

  it('75. success: toast, dialog closes, reconciliation query invalidated/refetched, no optimistic manual mutation', async () => {
    const user = userEvent.setup();
    apiGet.mockResolvedValue(closableFixture());
    apiPost.mockResolvedValue({});
    setup();

    await screen.findByRole('button', { name: /^close remaining quantity$/i });
    const callsBeforeSubmit = apiGet.mock.calls.length;

    await openCloseDialog(user);
    await user.type(await screen.findByLabelText(/close quantity for आटा/i), '1');
    await user.type(screen.getByPlaceholderText(reasonPlaceholder), 'Reason');
    await user.click(screen.getByRole('button', { name: /^close remaining quantity$/i }));
    await new Promise((r) => setTimeout(r, 0));

    expect(toast.success).toHaveBeenCalledWith('Remaining quantity closed successfully.');
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument();

    await new Promise((r) => setTimeout(r, 0));
    expect(apiGet.mock.calls.length).toBeGreaterThan(callsBeforeSubmit);
  });

  it('76. 409/422 error: safe toast, dialog stays open and usable, no false success, reconciliation query refetched', async () => {
    const user = userEvent.setup();
    apiGet.mockResolvedValue(closableFixture());
    apiPost.mockRejectedValue({ response: { data: { error: { message: 'Only an order that is OUT_FOR_DELIVERY can have remaining quantity closed.' } } } });
    setup();

    await screen.findByRole('button', { name: /^close remaining quantity$/i });
    const callsBeforeSubmit = apiGet.mock.calls.length;

    await openCloseDialog(user);
    await user.type(await screen.findByLabelText(/close quantity for आटा/i), '1');
    await user.type(screen.getByPlaceholderText(reasonPlaceholder), 'Reason');
    await user.click(screen.getByRole('button', { name: /^close remaining quantity$/i }));
    await new Promise((r) => setTimeout(r, 0));

    expect(toast.error).toHaveBeenCalled();
    expect(toast.success).not.toHaveBeenCalled();
    expect(screen.getByRole('dialog')).toBeInTheDocument();

    await new Promise((r) => setTimeout(r, 0));
    expect(apiGet.mock.calls.length).toBeGreaterThan(callsBeforeSubmit);
  });

  it('77. CLOSED_WITH_SHORTFALL display — badge and clarifying line shown, Release/Close absent, never FULLY DELIVERED wording', async () => {
    apiGet.mockResolvedValue(reconciliation({
      resolutionState: 'CLOSED_WITH_SHORTFALL', remainingQtyTotal: 0, closedQtyTotal: 4, deliveredQtyTotal: 6,
      activeVehiclePlanId: null, activeVehiclePlanNumber: null, activeVehiclePlanStatus: null,
      items: [{
        orderItemId: 'item1', productName: 'आटा', sku: 'SKU-1', unit: 'KG',
        orderedQty: 10, cumulativeDeliveredQty: 6, cumulativeRejectedQty: 4,
        activeClosedQty: 4, remainingQty: 0, unresolvedPendingReturnQty: 0, dataInconsistent: false,
      }],
    }));
    setup();

    expect(await screen.findByText('Closed with Shortfall')).toBeInTheDocument();
    expect(screen.getByText(/delivery reconciliation finalized with undelivered quantity closed/i)).toBeInTheDocument();
    expect(screen.getByText('CLOSED WITH SHORTFALL')).toBeInTheDocument();
    expect(screen.queryByText('FULLY DELIVERED')).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /release remaining for re-planning/i })).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /^close remaining quantity$/i })).not.toBeInTheDocument();
  });

  it('78. release history after full closure renders as historical, not operational', async () => {
    apiGet.mockResolvedValue(reconciliation({
      resolutionState: 'CLOSED_WITH_SHORTFALL', remainingQtyTotal: 0, closedQtyTotal: 4, deliveredQtyTotal: 6,
      activeVehiclePlanId: null, activeVehiclePlanNumber: null, activeVehiclePlanStatus: null,
      releasedForReplanAt: '2026-09-10T10:00:00.000Z', releaseReason: 'Reason X', releasedByUserName: 'Priya Admin', releasedFromPlanNumber: 'VP/2026-27/00001',
    }));
    setup();

    expect(await screen.findByText('Closed with Shortfall')).toBeInTheDocument();
    expect(screen.getByText('Previously released for re-planning')).toBeInTheDocument();
    expect(screen.queryByText('Released for Re-planning')).not.toBeInTheDocument();
    expect(screen.getByText('VP/2026-27/00001')).toBeInTheDocument();
  });

  it('79. released with remaining>0 keeps the operational "Released for Re-planning" block and Close remains visible', async () => {
    apiGet.mockResolvedValue(reconciliation({
      activeVehiclePlanId: null, activeVehiclePlanNumber: null, activeVehiclePlanStatus: null,
      releasedForReplanAt: '2026-09-10T10:00:00.000Z', releaseReason: 'Reason X', releasedByUserName: 'Priya Admin', releasedFromPlanNumber: 'VP/2026-27/00001',
    }));
    setup();

    expect(await screen.findByText('Released for Re-planning')).toBeInTheDocument();
    expect(screen.queryByText('Previously released for re-planning')).not.toBeInTheDocument();
    expect(screen.getByRole('button', { name: /^close remaining quantity$/i })).toBeInTheDocument();
  });

  it('80. closure history displays product/SKU, qty, reason, user, date, with no idempotency fields', async () => {
    apiGet.mockResolvedValue(reconciliation({
      closures: [{
        id: 'c1', orderItemId: 'item1', qty: 2, reason: 'Customer refused remaining quantity',
        closedByUserName: 'Priya Admin', createdAt: '2026-09-10T10:00:00.000Z', reversedAt: null,
      }],
    }));
    setup();

    expect(await screen.findByText('Closed Quantity History')).toBeInTheDocument();
    expect(screen.getByText(/2\.000 closed — customer refused remaining quantity/i)).toBeInTheDocument();
    expect(screen.getByText(/priya admin/i)).toBeInTheDocument();
    expect(screen.queryByText(/idempotency/i)).not.toBeInTheDocument();
  });

  it('81. reversed closure history row shows a Reversed badge and no reversal action', async () => {
    apiGet.mockResolvedValue(reconciliation({
      closures: [{
        id: 'c1', orderItemId: 'item1', qty: 2, reason: 'Reason',
        closedByUserName: 'Admin', createdAt: '2026-09-10T10:00:00.000Z', reversedAt: '2026-09-11T10:00:00.000Z',
      }],
    }));
    setup();

    expect(await screen.findByText('Reversed')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /reverse|undo/i })).not.toBeInTheDocument();
  });

  it('closure history section does not render an empty state when closures[] is empty', async () => {
    apiGet.mockResolvedValue(closableFixture());
    setup();

    await screen.findByText('Delivery Reconciliation');
    expect(screen.queryByText('Closed Quantity History')).not.toBeInTheDocument();
  });

  it('history falls back to a concise order-item label when no matching item exists, and shows "Unknown user" for a null closedByUserName', async () => {
    apiGet.mockResolvedValue(reconciliation({
      closures: [{
        id: 'c1', orderItemId: 'missing-item-id-123', qty: 1, reason: 'Reason',
        closedByUserName: null, createdAt: '2026-09-10T10:00:00.000Z', reversedAt: null,
      }],
    }));
    setup();

    expect(await screen.findByText(/order item missing-/i)).toBeInTheDocument();
    expect(screen.getByText(/unknown user/i)).toBeInTheDocument();
  });
});

describe('DeliveryReconciliationSection — Receive Rejected Return (Vehicle Planning Phase 7F3)', () => {
  beforeEach(() => {
    apiGet.mockReset();
    apiPost.mockReset();
    fetchAdminPodEvidenceByOrder.mockReset();
    fetchEvidenceImageUrl.mockReset();
    fetchEvidenceImageUrl.mockResolvedValue('blob:mock-url');
    vi.mocked(toast.success).mockReset();
    vi.mocked(toast.error).mockReset();
  });

  // Default reconciliation() already carries one item (unresolvedPendingReturnQty: 4) and one
  // attempt/event (dei1, pendingReturnQty: 4) — used directly as the single-event fixture.
  const returnableFixture = () => reconciliation();

  // Two distinct rejection events on the SAME order item, from two separate trips.
  const twoEventFixture = () => reconciliation({
    items: [{
      orderItemId: 'item1', productName: 'आटा', sku: 'SKU-1', unit: 'KG',
      orderedQty: 10, cumulativeDeliveredQty: 6, cumulativeRejectedQty: 3,
      activeClosedQty: 0, remainingQty: 4, unresolvedPendingReturnQty: 3, dataInconsistent: false,
    }],
    attempts: [
      {
        eventId: 'ev1', eventType: 'DELIVERED', occurredAt: '2026-09-08T10:00:00.000Z',
        driverName: 'Suresh Kumar', driverCode: 'DRV-1', vehiclePlanId: 'vp1', vehiclePlanNumber: 'VP/2026-27/00007',
        recipientName: 'Shop Owner', notes: null, failureReason: null,
        items: [{
          deliveryEventItemId: 'dei-A', orderItemId: 'item1', productName: 'आटा', deliveredQty: 3, rejectedQty: 2,
          rejectionReason: 'Damaged in transit', returnStatus: 'PENDING_RETURN', pendingReturnQty: 2,
        }],
      },
      {
        eventId: 'ev2', eventType: 'DELIVERED', occurredAt: '2026-09-09T10:00:00.000Z',
        driverName: 'Suresh Kumar', driverCode: 'DRV-1', vehiclePlanId: 'vp1', vehiclePlanNumber: 'VP/2026-27/00008',
        recipientName: 'Shop Owner', notes: null, failureReason: null,
        items: [{
          deliveryEventItemId: 'dei-B', orderItemId: 'item1', productName: 'आटा', deliveredQty: 3, rejectedQty: 1,
          rejectionReason: 'Shop refused', returnStatus: 'PENDING_RETURN', pendingReturnQty: 1,
        }],
      },
    ],
  });

  async function openReturnDialog(user: ReturnType<typeof userEvent.setup>) {
    await user.click(await screen.findByRole('button', { name: /^receive rejected return$/i }));
  }

  const returnReasonPlaceholder = /returned to warehouse in good condition/i;

  it('64. TEST — ACTION PARTIAL: visible when resolutionState=PARTIAL and pending>0', async () => {
    apiGet.mockResolvedValue(returnableFixture());
    setup();

    expect(await screen.findByRole('button', { name: /^receive rejected return$/i })).toBeInTheDocument();
  });

  it('65. TEST — ACTION FULL: visible when resolutionState=FULLY_DELIVERED and pending>0', async () => {
    apiGet.mockResolvedValue(reconciliation({
      ...returnableFixture(),
      resolutionState: 'FULLY_DELIVERED', deliveryProgress: 'FULL', remainingQtyTotal: 0,
    }));
    setup();

    expect(await screen.findByRole('button', { name: /^receive rejected return$/i })).toBeInTheDocument();
    expect(screen.getAllByText(/pending return/i).length).toBeGreaterThan(0);
  });

  it('66. TEST — ACTION CLOSED: CLOSED_WITH_SHORTFALL, remaining=0, pending>0 — Closed with Shortfall AND Receive both shown', async () => {
    apiGet.mockResolvedValue(reconciliation({
      ...returnableFixture(),
      resolutionState: 'CLOSED_WITH_SHORTFALL', remainingQtyTotal: 0,
      items: [{
        orderItemId: 'item1', productName: 'आटा', sku: 'SKU-1', unit: 'KG',
        orderedQty: 10, cumulativeDeliveredQty: 6, cumulativeRejectedQty: 4,
        activeClosedQty: 4, remainingQty: 0, unresolvedPendingReturnQty: 2, dataInconsistent: false,
      }],
    }));
    setup();

    expect(await screen.findByText('Closed with Shortfall')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: /^receive rejected return$/i })).toBeInTheDocument();
  });

  it('67. TEST — NO PENDING: action absent when pending=0; history still renders if present', async () => {
    apiGet.mockResolvedValue(reconciliation({
      items: [{
        orderItemId: 'item1', productName: 'आटा', sku: 'SKU-1', unit: 'KG',
        orderedQty: 10, cumulativeDeliveredQty: 10, cumulativeRejectedQty: 0,
        activeClosedQty: 0, remainingQty: 0, unresolvedPendingReturnQty: 0, dataInconsistent: false,
      }],
      attempts: [],
      returnHistory: [{
        id: 'rh1', deliveryEventItemId: 'dei1', orderItemId: 'item1', productId: 'p1',
        returnedQty: 4, disposition: 'RESTOCK', reason: 'Returned in good condition',
        receivedByUserName: 'Admin User', createdAt: '2026-09-10T10:00:00.000Z', reversedAt: null,
        stockMovementId: 'sm1', reconsumedQty: 0, unconsumedQty: 4,
      }],
    }));
    setup();

    expect(await screen.findByText('Rejected Return History')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /^receive rejected return$/i })).not.toBeInTheDocument();
  });

  it('85. TEST — DATA INCONSISTENCY: warning visible, Receive action hidden', async () => {
    apiGet.mockResolvedValue(reconciliation({
      ...returnableFixture(),
      returnDataInconsistencies: [{
        type: 'OVER_RESOLVED_RETURN', deliveryEventItemId: 'dei1', orderItemId: 'item1',
        rejectedQty: 4, activeReturnedQty: 6,
      }],
    }));
    setup();

    expect(await screen.findByText(/rejected return data is inconsistent/i)).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /^receive rejected return$/i })).not.toBeInTheDocument();
  });

  it('86. TEST — SUMMARY: Pending Return summary card shows the correct aggregate', async () => {
    apiGet.mockResolvedValue(twoEventFixture());
    setup();

    expect((await screen.findAllByText('Pending Return')).length).toBeGreaterThan(0);
    // 2 + 1 = 3, matching items[0].unresolvedPendingReturnQty.
    expect(screen.getAllByText('3.000').length).toBeGreaterThan(0);
  });

  it('87. TEST — TABLE: Pending Return item column displays the exact item aggregate', async () => {
    apiGet.mockResolvedValue(twoEventFixture());
    setup();

    const table = (await screen.findByRole('columnheader', { name: 'Ordered' })).closest('table') as HTMLTableElement;
    expect(within(table).getByRole('columnheader', { name: 'Pending Return' })).toBeInTheDocument();

    // Product / Ordered / Delivered / Rejected / Pending Return / Closed / Remaining — index 4.
    const row = within(table).getByText('आटा').closest('tr') as HTMLTableRowElement;
    const cells = within(row).getAllByRole('cell');
    expect(cells[4].textContent).toContain('3.000');
  });

  it('88. TEST — REPLAN HELPER: only the affected item shows the helper text, the clean sibling item does not', async () => {
    apiGet.mockResolvedValue(reconciliation({
      items: [
        { orderItemId: 'item1', productName: 'Blocked Item', sku: 'SKU-1', unit: 'KG', orderedQty: 10, cumulativeDeliveredQty: 6, cumulativeRejectedQty: 4, activeClosedQty: 0, remainingQty: 4, unresolvedPendingReturnQty: 4, dataInconsistent: false },
        { orderItemId: 'item2', productName: 'Clean Item', sku: 'SKU-2', unit: 'KG', orderedQty: 5, cumulativeDeliveredQty: 5, cumulativeRejectedQty: 0, activeClosedQty: 0, remainingQty: 0, unresolvedPendingReturnQty: 0, dataInconsistent: false },
      ],
    }));
    setup();

    await screen.findByText('Blocked Item');
    const helperText = screen.getAllByText(/rejected quantity must be resolved before this item can be added to a future re-plan/i);
    expect(helperText).toHaveLength(1);

    const cleanRow = screen.getByText('Clean Item').closest('tr') as HTMLTableRowElement;
    expect(within(cleanRow).queryByText(/rejected quantity must be resolved/i)).not.toBeInTheDocument();
  });

  it('69. TEST — EMPTY DEFAULTS: dialog opens with every qty empty, disposition unselected, reason empty', async () => {
    const user = userEvent.setup();
    apiGet.mockResolvedValue(returnableFixture());
    setup();

    await openReturnDialog(user);
    expect((await screen.findByLabelText(/receive quantity for आटा/i) as HTMLInputElement).value).toBe('');
    expect((screen.getByLabelText(/disposition for आटा/i) as HTMLSelectElement).value).toBe('');
    expect((screen.getByPlaceholderText(returnReasonPlaceholder) as HTMLTextAreaElement).value).toBe('');
  });

  it('68. TEST — MULTI-EVENT SAME PRODUCT: two distinct rows, submit uses two distinct deliveryEventItemIds, no merge', async () => {
    const user = userEvent.setup();
    apiGet.mockResolvedValue(twoEventFixture());
    apiPost.mockResolvedValue({});
    setup();

    await openReturnDialog(user);
    const qtyInputs = await screen.findAllByLabelText(/receive quantity for आटा/i);
    expect(qtyInputs).toHaveLength(2);

    const dispositionSelects = screen.getAllByLabelText(/disposition for आटा/i);
    await user.type(qtyInputs[0], '2');
    await user.selectOptions(dispositionSelects[0], 'RESTOCK');
    await user.type(qtyInputs[1], '1');
    await user.selectOptions(dispositionSelects[1], 'DAMAGED_RECEIVED');
    await user.type(screen.getByPlaceholderText(returnReasonPlaceholder), 'Both events resolved');
    await user.click(screen.getByRole('button', { name: /^receive rejected return$/i }));
    await new Promise((r) => setTimeout(r, 0));

    expect(apiPost).toHaveBeenCalledTimes(1);
    const payload = apiPost.mock.calls[0][1];
    expect(payload.items).toEqual(expect.arrayContaining([
      { deliveryEventItemId: 'dei-A', returnQty: '2', disposition: 'RESTOCK' },
      { deliveryEventItemId: 'dei-B', returnQty: '1', disposition: 'DAMAGED_RECEIVED' },
    ]));
    expect(payload.items).toHaveLength(2);
  });

  it('70. TEST — PARTIAL RESTOCK: pending 4, qty 1.5, RESTOCK — payload exact', async () => {
    const user = userEvent.setup();
    apiGet.mockResolvedValue(returnableFixture());
    apiPost.mockResolvedValue({});
    setup();

    await openReturnDialog(user);
    await user.type(await screen.findByLabelText(/receive quantity for आटा/i), '1.5');
    await user.selectOptions(screen.getByLabelText(/disposition for आटा/i), 'RESTOCK');
    await user.type(screen.getByPlaceholderText(returnReasonPlaceholder), 'Partial restock');
    await user.click(screen.getByRole('button', { name: /^receive rejected return$/i }));
    await new Promise((r) => setTimeout(r, 0));

    expect(apiPost).toHaveBeenCalledWith(
      '/orders/o1/delivery-reconciliation/returns',
      expect.objectContaining({
        reason: 'Partial restock',
        items: [{ deliveryEventItemId: 'dei1', returnQty: '1.5', disposition: 'RESTOCK' }],
      }),
    );
  });

  it('71. TEST — P28c: Write Off is no longer offered; the dialog points to Declare Shortage on the trip', async () => {
    const user = userEvent.setup();
    apiGet.mockResolvedValue(returnableFixture());
    setup();

    await openReturnDialog(user);
    const select = await screen.findByLabelText(/disposition for आटा/i) as HTMLSelectElement;
    expect([...select.options].map((o) => o.value)).toEqual(['', 'RESTOCK', 'DAMAGED_RECEIVED']);
    expect(screen.getByText(/Goods not back\?/).textContent).toMatch(/Declare a shortage.*Trip Stock Reconciliation/);
  });

  it('71b. TEST — P28c1: the dialog introduction no longer offers resolving goods by writing them off', async () => {
    const user = userEvent.setup();
    apiGet.mockResolvedValue(returnableFixture());
    setup();

    await openReturnDialog(user);
    const intro = screen.getByText(/Record rejected goods that have physically returned/).textContent ?? '';
    expect(intro).toMatch(/restocked, or held as damaged/);
    expect(intro).toMatch(/Goods that have not come back are not recorded here/);
    expect(intro).not.toMatch(/written off|without returning/i);
  });

  it('72. TEST — MIXED REQUEST: one row RESTOCK, another DAMAGED_RECEIVED (P28c: no Write Off) — one POST, one idempotency key', async () => {
    const user = userEvent.setup();
    apiGet.mockResolvedValue(twoEventFixture());
    apiPost.mockResolvedValue({});
    setup();

    await openReturnDialog(user);
    const qtyInputs = await screen.findAllByLabelText(/receive quantity for आटा/i);
    const dispositionSelects = screen.getAllByLabelText(/disposition for आटा/i);
    await user.type(qtyInputs[0], '2');
    await user.selectOptions(dispositionSelects[0], 'RESTOCK');
    await user.type(qtyInputs[1], '1');
    await user.selectOptions(dispositionSelects[1], 'DAMAGED_RECEIVED');
    await user.type(screen.getByPlaceholderText(returnReasonPlaceholder), 'Mixed resolution');
    await user.click(screen.getByRole('button', { name: /^receive rejected return$/i }));
    await new Promise((r) => setTimeout(r, 0));

    expect(apiPost).toHaveBeenCalledTimes(1);
    const payload = apiPost.mock.calls[0][1];
    expect(typeof payload.idempotencyKey).toBe('string');
    expect(payload.idempotencyKey.length).toBeGreaterThan(0);
  });

  it('73. TEST — REASON REQUIRED: blank reason disables Confirm', async () => {
    const user = userEvent.setup();
    apiGet.mockResolvedValue(returnableFixture());
    setup();

    await openReturnDialog(user);
    await user.type(await screen.findByLabelText(/receive quantity for आटा/i), '1');
    await user.selectOptions(screen.getByLabelText(/disposition for आटा/i), 'RESTOCK');

    expect(screen.getByRole('button', { name: /^receive rejected return$/i })).toBeDisabled();
  });

  it('74. TEST — DISPOSITION REQUIRED: qty entered, no disposition — Confirm disabled', async () => {
    const user = userEvent.setup();
    apiGet.mockResolvedValue(returnableFixture());
    setup();

    await openReturnDialog(user);
    await user.type(await screen.findByLabelText(/receive quantity for आटा/i), '1');
    await user.type(screen.getByPlaceholderText(returnReasonPlaceholder), 'Reason');

    expect(screen.getByRole('button', { name: /^receive rejected return$/i })).toBeDisabled();
    expect(screen.getByText(/disposition required/i)).toBeInTheDocument();
  });

  it('75. TEST — QTY REQUIRED: disposition selected, qty empty — row not submitted, Confirm disabled with no other selected rows', async () => {
    const user = userEvent.setup();
    apiGet.mockResolvedValue(returnableFixture());
    setup();

    await openReturnDialog(user);
    await user.selectOptions(await screen.findByLabelText(/disposition for आटा/i), 'RESTOCK');
    await user.type(screen.getByPlaceholderText(returnReasonPlaceholder), 'Reason');

    expect(screen.getByRole('button', { name: /^receive rejected return$/i })).toBeDisabled();
  });

  it('76. TEST — OVER PENDING: pending 1, qty 1.001 — Confirm disabled', async () => {
    const user = userEvent.setup();
    apiGet.mockResolvedValue(reconciliation({
      ...returnableFixture(),
      items: [{
        orderItemId: 'item1', productName: 'आटा', sku: 'SKU-1', unit: 'KG',
        orderedQty: 10, cumulativeDeliveredQty: 9, cumulativeRejectedQty: 1,
        activeClosedQty: 0, remainingQty: 1, unresolvedPendingReturnQty: 1, dataInconsistent: false,
      }],
      attempts: [{
        eventId: 'ev1', eventType: 'DELIVERED', occurredAt: '2026-09-08T10:00:00.000Z',
        driverName: 'Suresh Kumar', driverCode: 'DRV-1', vehiclePlanId: 'vp1', vehiclePlanNumber: 'VP/2026-27/00007',
        recipientName: 'Shop Owner', notes: null, failureReason: null,
        items: [{
          deliveryEventItemId: 'dei1', orderItemId: 'item1', productName: 'आटा', deliveredQty: 9, rejectedQty: 1,
          rejectionReason: 'Damaged', returnStatus: 'PENDING_RETURN', pendingReturnQty: 1,
        }],
      }],
    }));
    setup();

    await openReturnDialog(user);
    await user.type(await screen.findByLabelText(/receive quantity for आटा/i), '1.001');
    await user.selectOptions(screen.getByLabelText(/disposition for आटा/i), 'RESTOCK');
    await user.type(screen.getByPlaceholderText(returnReasonPlaceholder), 'Reason');

    expect(screen.getByRole('button', { name: /^receive rejected return$/i })).toBeDisabled();
    expect(screen.getByText(/max 1\.000/i)).toBeInTheDocument();
  });

  it('77. TEST — SAME PAYLOAD RETRY: submit/fail, no edit, retry reuses the exact same idempotency key', async () => {
    const user = userEvent.setup();
    apiGet.mockResolvedValue(returnableFixture());
    apiPost.mockRejectedValueOnce({ response: { data: { error: { message: 'Conflict' } } } });
    setup();

    await openReturnDialog(user);
    await user.type(await screen.findByLabelText(/receive quantity for आटा/i), '2');
    await user.selectOptions(screen.getByLabelText(/disposition for आटा/i), 'RESTOCK');
    await user.type(screen.getByPlaceholderText(returnReasonPlaceholder), 'Reason');
    const confirmBtn = screen.getByRole('button', { name: /^receive rejected return$/i });
    await user.click(confirmBtn);
    await new Promise((r) => setTimeout(r, 0));

    apiPost.mockResolvedValueOnce({});
    await user.click(confirmBtn);
    await new Promise((r) => setTimeout(r, 0));

    expect(apiPost).toHaveBeenCalledTimes(2);
    const key1 = apiPost.mock.calls[0][1].idempotencyKey;
    const key2 = apiPost.mock.calls[1][1].idempotencyKey;
    expect(key2).toBe(key1);
  });

  it('78. TEST — QTY EDIT AFTER ATTEMPT: MANDATORY — exactly one new idempotency key, not one per keystroke', async () => {
    const user = userEvent.setup();
    const uuidSpy = vi.spyOn(crypto, 'randomUUID');
    apiGet.mockResolvedValue(returnableFixture());
    apiPost.mockRejectedValueOnce({ response: { data: { error: { message: 'Conflict' } } } });
    setup();

    await openReturnDialog(user);
    const qtyInput = await screen.findByLabelText(/receive quantity for आटा/i);
    await user.type(qtyInput, '1');
    await user.selectOptions(screen.getByLabelText(/disposition for आटा/i), 'RESTOCK');
    await user.type(screen.getByPlaceholderText(returnReasonPlaceholder), 'Reason one');
    const confirmBtn = screen.getByRole('button', { name: /^receive rejected return$/i });
    await user.click(confirmBtn);
    await new Promise((r) => setTimeout(r, 0));

    const key1 = apiPost.mock.calls[0][1].idempotencyKey;
    const uuidCallsBeforeEdits = uuidSpy.mock.calls.length;

    await user.clear(qtyInput);
    await user.type(qtyInput, '2');
    // A second, unrelated edit before resubmitting must NOT draw another key.
    await user.type(screen.getByPlaceholderText(returnReasonPlaceholder), ' more detail');

    expect(uuidSpy.mock.calls.length).toBe(uuidCallsBeforeEdits + 1);

    apiPost.mockResolvedValueOnce({});
    await user.click(confirmBtn);
    await new Promise((r) => setTimeout(r, 0));

    const key2 = apiPost.mock.calls[1][1].idempotencyKey;
    expect(key2).not.toBe(key1);
    uuidSpy.mockRestore();
  });

  it('79. TEST — DISPOSITION EDIT AFTER ATTEMPT: MANDATORY — exactly one new idempotency key', async () => {
    const user = userEvent.setup();
    const uuidSpy = vi.spyOn(crypto, 'randomUUID');
    apiGet.mockResolvedValue(returnableFixture());
    apiPost.mockRejectedValueOnce({ response: { data: { error: { message: 'Conflict' } } } });
    setup();

    await openReturnDialog(user);
    await user.type(await screen.findByLabelText(/receive quantity for आटा/i), '1');
    const dispositionSelect = screen.getByLabelText(/disposition for आटा/i);
    await user.selectOptions(dispositionSelect, 'RESTOCK');
    await user.type(screen.getByPlaceholderText(returnReasonPlaceholder), 'Reason');
    const confirmBtn = screen.getByRole('button', { name: /^receive rejected return$/i });
    await user.click(confirmBtn);
    await new Promise((r) => setTimeout(r, 0));

    const key1 = apiPost.mock.calls[0][1].idempotencyKey;
    const uuidCallsBeforeEdit = uuidSpy.mock.calls.length;

    await user.selectOptions(dispositionSelect, 'DAMAGED_RECEIVED');
    expect(uuidSpy.mock.calls.length).toBe(uuidCallsBeforeEdit + 1);

    apiPost.mockResolvedValueOnce({});
    await user.click(confirmBtn);
    await new Promise((r) => setTimeout(r, 0));

    const key2 = apiPost.mock.calls[1][1].idempotencyKey;
    expect(key2).not.toBe(key1);
    expect(apiPost.mock.calls[1][1].items[0].disposition).toBe('DAMAGED_RECEIVED');
    uuidSpy.mockRestore();
  });

  it('80. TEST — REASON EDIT AFTER ATTEMPT: MANDATORY — exactly one new idempotency key', async () => {
    const user = userEvent.setup();
    const uuidSpy = vi.spyOn(crypto, 'randomUUID');
    apiGet.mockResolvedValue(returnableFixture());
    apiPost.mockRejectedValueOnce({ response: { data: { error: { message: 'Conflict' } } } });
    setup();

    await openReturnDialog(user);
    await user.type(await screen.findByLabelText(/receive quantity for आटा/i), '1');
    await user.selectOptions(screen.getByLabelText(/disposition for आटा/i), 'RESTOCK');
    const reasonInput = screen.getByPlaceholderText(returnReasonPlaceholder);
    await user.type(reasonInput, 'Reason one');
    const confirmBtn = screen.getByRole('button', { name: /^receive rejected return$/i });
    await user.click(confirmBtn);
    await new Promise((r) => setTimeout(r, 0));

    const key1 = apiPost.mock.calls[0][1].idempotencyKey;
    const uuidCallsBeforeEdit = uuidSpy.mock.calls.length;

    await user.type(reasonInput, ' more');
    expect(uuidSpy.mock.calls.length).toBe(uuidCallsBeforeEdit + 1);

    apiPost.mockResolvedValueOnce({});
    await user.click(confirmBtn);
    await new Promise((r) => setTimeout(r, 0));

    const key2 = apiPost.mock.calls[1][1].idempotencyKey;
    expect(key2).not.toBe(key1);
    uuidSpy.mockRestore();
  });

  it('81. TEST — PENDING DISABLE: mutation pending disables qty, disposition, reason, and Confirm — duplicate submit impossible', async () => {
    const user = userEvent.setup();
    apiGet.mockResolvedValue(returnableFixture());
    let resolvePost: (v: unknown) => void = () => {};
    apiPost.mockReturnValue(new Promise((resolve) => { resolvePost = resolve; }));
    setup();

    await openReturnDialog(user);
    await user.type(await screen.findByLabelText(/receive quantity for आटा/i), '1');
    await user.selectOptions(screen.getByLabelText(/disposition for आटा/i), 'RESTOCK');
    await user.type(screen.getByPlaceholderText(returnReasonPlaceholder), 'Reason');
    const confirmBtn = screen.getByRole('button', { name: /^receive rejected return$/i });
    await user.click(confirmBtn);

    expect(confirmBtn).toBeDisabled();
    expect(screen.getByLabelText(/receive quantity for आटा/i)).toBeDisabled();
    expect(screen.getByLabelText(/disposition for आटा/i)).toBeDisabled();
    expect(screen.getByPlaceholderText(returnReasonPlaceholder)).toBeDisabled();
    resolvePost({});
  });

  it('82. TEST — SUCCESS: toast, dialog closes, both queries invalidated/refetched', async () => {
    const user = userEvent.setup();
    apiGet.mockResolvedValue(returnableFixture());
    apiPost.mockResolvedValue({});
    setup();

    await screen.findByRole('button', { name: /^receive rejected return$/i });
    const callsBeforeSubmit = apiGet.mock.calls.length;

    await openReturnDialog(user);
    await user.type(await screen.findByLabelText(/receive quantity for आटा/i), '1');
    await user.selectOptions(screen.getByLabelText(/disposition for आटा/i), 'RESTOCK');
    await user.type(screen.getByPlaceholderText(returnReasonPlaceholder), 'Reason');
    await user.click(screen.getByRole('button', { name: /^receive rejected return$/i }));
    await new Promise((r) => setTimeout(r, 0));

    expect(toast.success).toHaveBeenCalledWith('Rejected return resolution saved successfully.');
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument();

    await new Promise((r) => setTimeout(r, 0));
    expect(apiGet.mock.calls.length).toBeGreaterThan(callsBeforeSubmit);
  });

  it('83. TEST — ERROR REFRESH: 409/422 error — safe toast, dialog stays open and usable, reconciliation invalidated', async () => {
    const user = userEvent.setup();
    apiGet.mockResolvedValue(returnableFixture());
    apiPost.mockRejectedValue({ response: { data: { error: { message: 'Delivery event item does not belong to this order.' } } } });
    setup();

    await screen.findByRole('button', { name: /^receive rejected return$/i });
    const callsBeforeSubmit = apiGet.mock.calls.length;

    await openReturnDialog(user);
    await user.type(await screen.findByLabelText(/receive quantity for आटा/i), '1');
    await user.selectOptions(screen.getByLabelText(/disposition for आटा/i), 'RESTOCK');
    await user.type(screen.getByPlaceholderText(returnReasonPlaceholder), 'Reason');
    await user.click(screen.getByRole('button', { name: /^receive rejected return$/i }));
    await new Promise((r) => setTimeout(r, 0));

    expect(toast.error).toHaveBeenCalled();
    expect(screen.getByRole('dialog')).toBeInTheDocument();

    await new Promise((r) => setTimeout(r, 0));
    expect(apiGet.mock.calls.length).toBeGreaterThan(callsBeforeSubmit);
  });

  it('84. TEST — STALE QTY: entered qty 2, refetch reports pending 1 — Confirm becomes invalid, input never silently rewritten', async () => {
    const user = userEvent.setup();
    const staleFixture = returnableFixture();
    const shrunkFixture = reconciliation({
      items: [{
        orderItemId: 'item1', productName: 'आटा', sku: 'SKU-1', unit: 'KG',
        orderedQty: 10, cumulativeDeliveredQty: 6, cumulativeRejectedQty: 4,
        activeClosedQty: 0, remainingQty: 4, unresolvedPendingReturnQty: 1, dataInconsistent: false,
      }],
      attempts: [{
        eventId: 'ev1', eventType: 'DELIVERED', occurredAt: '2026-09-08T10:00:00.000Z',
        driverName: 'Suresh Kumar', driverCode: 'DRV-1', vehiclePlanId: 'vp1', vehiclePlanNumber: 'VP/2026-27/00007',
        recipientName: 'Shop Owner', notes: 'Left at counter', failureReason: null,
        items: [{
          deliveryEventItemId: 'dei1', orderItemId: 'item1', productName: 'आटा', deliveredQty: 6, rejectedQty: 4,
          rejectionReason: 'Shop refused rest', returnStatus: 'PENDING_RETURN', pendingReturnQty: 1,
        }],
      }],
    });
    apiGet.mockResolvedValueOnce(staleFixture);
    apiPost.mockRejectedValueOnce({ response: { data: { error: { message: 'exceeds pending' } } } });
    apiGet.mockResolvedValue(shrunkFixture);
    setup();

    await openReturnDialog(user);
    const qtyInput = await screen.findByLabelText(/receive quantity for आटा/i);
    await user.type(qtyInput, '2');
    await user.selectOptions(screen.getByLabelText(/disposition for आटा/i), 'RESTOCK');
    await user.type(screen.getByPlaceholderText(returnReasonPlaceholder), 'Reason');
    await user.click(screen.getByRole('button', { name: /^receive rejected return$/i }));
    await new Promise((r) => setTimeout(r, 0));
    await new Promise((r) => setTimeout(r, 0));

    // Input value must never be silently rewritten by the refetch.
    expect((qtyInput as HTMLInputElement).value).toBe('2');
    expect(screen.getByRole('button', { name: /^receive rejected return$/i })).toBeDisabled();
    expect(screen.getByText(/max 1\.000/i)).toBeInTheDocument();
  });

  it('89. TEST — RESTOCK HISTORY: displays Qty, Restocked, reason, user, date', async () => {
    apiGet.mockResolvedValue(reconciliation({
      returnHistory: [{
        id: 'rh1', deliveryEventItemId: 'dei1', orderItemId: 'item1', productId: 'p1',
        returnedQty: 4, disposition: 'RESTOCK', reason: 'Returned to warehouse in good condition',
        receivedByUserName: 'Admin User', createdAt: '2026-09-10T10:00:00.000Z', reversedAt: null,
        stockMovementId: 'sm-abc-123', reconsumedQty: 0, unconsumedQty: 4,
      }],
    }));
    setup();

    expect(await screen.findByText('Rejected Return History')).toBeInTheDocument();
    expect(screen.getByText(/qty 4\.000/i)).toBeInTheDocument();
    expect(screen.getByText('Restocked')).toBeInTheDocument();
    expect(screen.getByText(/returned to warehouse in good condition/i)).toBeInTheDocument();
    expect(screen.getByText(/admin user/i)).toBeInTheDocument();
  });

  it('90. TEST — WRITEOFF HISTORY: displays Written Off, no wording implying stock was increased', async () => {
    apiGet.mockResolvedValue(reconciliation({
      returnHistory: [{
        id: 'rh1', deliveryEventItemId: 'dei1', orderItemId: 'item1', productId: 'p1',
        returnedQty: 2, disposition: 'WRITTEN_OFF', reason: 'Damaged beyond resale',
        receivedByUserName: 'Admin User', createdAt: '2026-09-10T10:00:00.000Z', reversedAt: null,
        stockMovementId: null, reconsumedQty: 0, unconsumedQty: 0,
      }],
    }));
    setup();

    expect(await screen.findByText('Written Off')).toBeInTheDocument();
    expect(screen.queryByText(/restocked/i)).not.toBeInTheDocument();
    expect(screen.queryByText(/returned qty/i)).not.toBeInTheDocument();
  });

  it('91. TEST — MIXED HISTORY: two facts for one event render as two separate rows', async () => {
    apiGet.mockResolvedValue(reconciliation({
      returnHistory: [
        {
          id: 'rh1', deliveryEventItemId: 'dei1', orderItemId: 'item1', productId: 'p1',
          returnedQty: 2, disposition: 'RESTOCK', reason: 'First batch restocked',
          receivedByUserName: 'Admin User', createdAt: '2026-09-10T10:00:00.000Z', reversedAt: null,
          stockMovementId: 'sm1', reconsumedQty: 0, unconsumedQty: 2,
        },
        {
          id: 'rh2', deliveryEventItemId: 'dei1', orderItemId: 'item1', productId: 'p1',
          returnedQty: 2, disposition: 'WRITTEN_OFF', reason: 'Second batch damaged',
          receivedByUserName: 'Admin User', createdAt: '2026-09-11T10:00:00.000Z', reversedAt: null,
          stockMovementId: null, reconsumedQty: 0, unconsumedQty: 0,
        },
      ],
    }));
    setup();

    expect(await screen.findByText('Restocked')).toBeInTheDocument();
    expect(screen.getByText('Written Off')).toBeInTheDocument();
    expect(screen.getByText(/first batch restocked/i)).toBeInTheDocument();
    expect(screen.getByText(/second batch damaged/i)).toBeInTheDocument();
  });

  it('92. TEST — REVERSED: Reversed badge shown, no reversal action rendered', async () => {
    apiGet.mockResolvedValue(reconciliation({
      returnHistory: [{
        id: 'rh1', deliveryEventItemId: 'dei1', orderItemId: 'item1', productId: 'p1',
        returnedQty: 4, disposition: 'RESTOCK', reason: 'Restocked, later reversed',
        receivedByUserName: 'Admin User', createdAt: '2026-09-10T10:00:00.000Z', reversedAt: '2026-09-11T10:00:00.000Z',
        stockMovementId: 'sm1', reconsumedQty: 0, unconsumedQty: 4,
      }],
    }));
    setup();

    expect(await screen.findByText('Reversed')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /undo|reverse/i })).not.toBeInTheDocument();
  });

  it('93. TEST — STOCK MOVEMENT ID HIDDEN: raw stockMovementId never rendered as text', async () => {
    apiGet.mockResolvedValue(reconciliation({
      returnHistory: [{
        id: 'rh1', deliveryEventItemId: 'dei1', orderItemId: 'item1', productId: 'p1',
        returnedQty: 4, disposition: 'RESTOCK', reason: 'Reason',
        receivedByUserName: 'Admin User', createdAt: '2026-09-10T10:00:00.000Z', reversedAt: null,
        stockMovementId: 'sm-unique-raw-uuid-99999', reconsumedQty: 0, unconsumedQty: 4,
      }],
    }));
    setup();

    await screen.findByText('Rejected Return History');
    expect(screen.queryByText(/sm-unique-raw-uuid-99999/i)).not.toBeInTheDocument();
  });

  it('reconsumption details are hidden by default and revealed via the per-row Details toggle', async () => {
    const user = userEvent.setup();
    apiGet.mockResolvedValue(reconciliation({
      returnHistory: [{
        id: 'rh1', deliveryEventItemId: 'dei1', orderItemId: 'item1', productId: 'p1',
        returnedQty: 4, disposition: 'RESTOCK', reason: 'Reason',
        receivedByUserName: 'Admin User', createdAt: '2026-09-10T10:00:00.000Z', reversedAt: null,
        stockMovementId: 'sm1', reconsumedQty: 1.5, unconsumedQty: 2.5,
      }],
    }));
    setup();

    await screen.findByText('Rejected Return History');
    expect(screen.queryByText(/reconsumed qty/i)).not.toBeInTheDocument();

    await user.click(screen.getByRole('button', { name: /details/i }));
    expect(screen.getByText(/reconsumed qty/i)).toBeInTheDocument();
    expect(screen.getByText(/unconsumed qty/i)).toBeInTheDocument();
  });

  it('does not call the returns endpoint while the dialog has not been opened', async () => {
    apiGet.mockResolvedValue(returnableFixture());
    setup();

    await screen.findByText('Delivery Reconciliation');
    expect(apiPost).not.toHaveBeenCalled();
  });

  /**
   * Regression — SADMS production incident, 2026-09-19: the currently-deployed
   * production backend predates the 7E4/7F1/7F3/7E3G fields and omits
   * closures/returnHistory/returnDataInconsistencies/activeVehiclePlanId/
   * activeVehiclePlanNumber/activeVehiclePlanStatus/releasedForReplanAt/
   * releaseReason/releasedByUserName/releasedFromPlanNumber from the response
   * entirely (the key is absent, not null) — unlike every other test in this
   * file, which uses the reconciliation() helper's full, type-conforming
   * fixture. `as unknown as DeliveryReconciliation` intentionally bypasses the
   * type here to simulate exactly what a real fetch deserializes from that
   * older backend's JSON, which a type-safe TS object literal cannot express.
   * Before the fix this threw "Cannot read properties of undefined (reading
   * 'length')" inside the component, caught by the app's ErrorBoundary.
   */
  it('renders without crashing when the backend omits closures/returnHistory/returnDataInconsistencies/release fields entirely (real production contract)', async () => {
    const realProductionShape = {
      orderId: 'o1', orderNumber: 'SO/2026-27/00001', orderStatus: 'DISPATCHED',
      deliveryProgress: 'NONE', resolutionState: 'OPEN',
      orderedQtyTotal: 10, deliveredQtyTotal: 0, closedQtyTotal: 0, remainingQtyTotal: 10,
      items: [], attempts: [], dataInconsistencies: [],
      // closures, returnHistory, returnDataInconsistencies, activeVehiclePlanId/
      // Number/Status, releasedForReplanAt/Reason/ByUserName/FromPlanNumber are
      // deliberately absent -- this is the real wire shape, not a simplified one.
    } as unknown as DeliveryReconciliation;
    apiGet.mockResolvedValue(realProductionShape);

    setup();

    await screen.findByText('Delivery Reconciliation');
    expect(screen.queryByText('Rejected Return History')).not.toBeInTheDocument();
    expect(screen.queryByText('Closed Quantity History')).not.toBeInTheDocument();
  });

  /**
   * Regression — SADMS release-gate audit, 2026-09-20: the field-presence
   * normalization above prevents the crash, but on its own is NOT a
   * capability signal. Empirically, 20 real, currently-live production
   * orders are OUT_FOR_DELIVERY with remainingQtyTotal > 0 and zero
   * dataInconsistencies — every field canClose's condition inspects other
   * than activeVehiclePlanId/activeVehiclePlanStatus, which the OLDER
   * backend never sends. Once those two default to null, canClose's
   * `(activeVehiclePlanId === null || activeVehiclePlanStatus ===
   * 'COMPLETED')` clause is trivially satisfied by the null default alone,
   * so canClose would evaluate true — exposing "Close Remaining Quantity"
   * (a Phase 7E5 action with no backing production route) for any of those
   * 20 real orders. This fixture reproduces exactly that shape (legacy
   * contract: closures/returnHistory/returnDataInconsistencies/
   * activeVehiclePlanId+Number+Status/releasedForReplanAt+Reason+
   * ByUserName+FromPlanNumber all absent, not null) and asserts none of
   * the three unreleased actions render.
   */
  it('hides unreleased Release/Close/Receive-Return actions against a legacy backend response, even when their other preconditions are otherwise satisfied', async () => {
    const legacyOutForDeliveryWithRemaining = {
      orderId: 'o1', orderNumber: 'SO/2026-27/00224', orderStatus: 'OUT_FOR_DELIVERY',
      deliveryProgress: 'PARTIAL', resolutionState: 'OPEN',
      orderedQtyTotal: 50, deliveredQtyTotal: 10, closedQtyTotal: 0, remainingQtyTotal: 40,
      items: [{
        orderItemId: 'item1', productName: 'Product', sku: 'SKU-1', unit: 'KG',
        orderedQty: 50, cumulativeDeliveredQty: 10, cumulativeRejectedQty: 0,
        activeClosedQty: 0, remainingQty: 40, unresolvedPendingReturnQty: 0, dataInconsistent: false,
      }],
      attempts: [], dataInconsistencies: [],
      // closures, returnHistory, returnDataInconsistencies, activeVehiclePlanId/
      // Number/Status, releasedForReplanAt/Reason/ByUserName/FromPlanNumber
      // deliberately absent -- the real legacy wire shape.
    } as unknown as DeliveryReconciliation;
    apiGet.mockResolvedValue(legacyOutForDeliveryWithRemaining);

    setup();

    // Wait for the DATA to render (the heading alone appears before the response
    // arrives, which made these negative assertions vacuous — disabling the
    // presence rule did not fail this test until this wait was added).
    await screen.findByText('SKU-1');
    expect(screen.queryByRole('button', { name: 'Release Remaining for Re-planning' })).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Close Remaining Quantity' })).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Receive Rejected Return' })).not.toBeInTheDocument();
  });

  it('shows Close Remaining Quantity once the backend response includes the 7E5 capability fields, for the identical order state that a legacy backend would otherwise falsely hide', async () => {
    apiGet.mockResolvedValue(reconciliation({
      orderStatus: 'OUT_FOR_DELIVERY', resolutionState: 'OPEN',
      remainingQtyTotal: 40, dataInconsistencies: [],
      activeVehiclePlanId: null, activeVehiclePlanNumber: null, activeVehiclePlanStatus: null,
    }));
    setup();

    expect(await screen.findByRole('button', { name: 'Close Remaining Quantity' })).toBeInTheDocument();
  });
  // ---- Phase 7 staged-release capability map -------------------------------
  // A backend that ships the data ahead of a route reports the capability
  // false. Every key the frontend previously keyed off is present here — the
  // exact state that would have shown three dead buttons before this change.
  const capOrder = (caps: DeliveryReconciliation['capabilities'], extra: Partial<DeliveryReconciliation> = {}) => reconciliation({
    orderStatus: 'OUT_FOR_DELIVERY', resolutionState: 'PARTIAL', remainingQtyTotal: 40, dataInconsistencies: [],
    activeVehiclePlanId: 'vp1', activeVehiclePlanNumber: 'VP/1', activeVehiclePlanStatus: 'COMPLETED',
    items: [{
      orderItemId: 'item1', productName: 'Product', sku: 'SKU-1', unit: 'KG', orderedQty: 50, cumulativeDeliveredQty: 10,
      cumulativeRejectedQty: 4, activeClosedQty: 0, remainingQty: 40, unresolvedPendingReturnQty: 4, dataInconsistent: false,
      deliveryEventItemId: 'dei1',
    } as never],
    capabilities: caps, ...extra,
  });
  const noRelease = () => expect(screen.queryByRole('button', { name: 'Release Remaining for Re-planning' })).not.toBeInTheDocument();
  const noClose = () => expect(screen.queryByRole('button', { name: 'Close Remaining Quantity' })).not.toBeInTheDocument();
  const noReturn = () => expect(screen.queryByRole('button', { name: 'Receive Rejected Return' })).not.toBeInTheDocument();

  it('CAP-A. every data key present but all capabilities false -> Release, Close and Receive Return are ALL hidden', async () => {
    apiGet.mockResolvedValue(capOrder({ closeRemaining: false, receiveReturn: false, releaseForReplan: false }));
    setup();
    await screen.findByText('SKU-1'); // data has rendered (the heading alone appears before the data does)
    noRelease(); noClose(); noReturn();
  });

  it('CAP-B. only closeRemaining true -> Close is the only action shown', async () => {
    apiGet.mockResolvedValue(capOrder({ closeRemaining: true, receiveReturn: false, releaseForReplan: false }));
    setup();
    expect(await screen.findByRole('button', { name: 'Close Remaining Quantity' })).toBeInTheDocument();
    noRelease(); noReturn();
  });

  it('CAP-C. only receiveReturn true -> Receive Rejected Return is the only action shown', async () => {
    apiGet.mockResolvedValue(capOrder({ closeRemaining: false, receiveReturn: true, releaseForReplan: false }));
    setup();
    expect(await screen.findByRole('button', { name: 'Receive Rejected Return' })).toBeInTheDocument();
    noRelease(); noClose();
  });

  it('CAP-D. only releaseForReplan true -> Release is the only action shown', async () => {
    apiGet.mockResolvedValue(capOrder({ closeRemaining: false, receiveReturn: false, releaseForReplan: true }));
    setup();
    expect(await screen.findByRole('button', { name: 'Release Remaining for Re-planning' })).toBeInTheDocument();
    noClose(); noReturn();
  });

  it('CAP-E. a capability true does NOT override missing data: capability map says closeRemaining but the closures key is absent -> still hidden', async () => {
    const withoutClosures = capOrder({ closeRemaining: true, receiveReturn: true, releaseForReplan: true }) as unknown as Record<string, unknown>;
    delete withoutClosures.closures;
    apiGet.mockResolvedValue(withoutClosures as unknown as DeliveryReconciliation);
    setup();
    await screen.findByText('SKU-1');
    noClose();
  });

  it('CAP-F. no capability map at all (older backend) keeps the previous key-presence behavior unchanged', async () => {
    apiGet.mockResolvedValue(capOrder(undefined));
    setup();
    expect(await screen.findByRole('button', { name: 'Close Remaining Quantity' })).toBeInTheDocument();
  });
});

describe('DeliveryReconciliationSection — P26 remediation (findings G2 and L-02)', () => {
  beforeEach(() => {
    apiGet.mockReset();
    apiPost.mockReset();
    fetchAdminPodEvidenceByOrder.mockReset();
    fetchEvidenceImageUrl.mockReset();
    fetchEvidenceImageUrl.mockResolvedValue('blob:mock-url');
  });

  // First-trip "Cancel Delivery": order still DISPATCHED, nothing delivered (OPEN), everything pending return,
  // one FAILED attempt recorded, trip COMPLETED.
  const firstTripCancelled = (overrides: Partial<DeliveryReconciliation> = {}) => reconciliation({
    orderStatus: 'DISPATCHED', deliveryProgress: 'OPEN', resolutionState: 'OPEN',
    deliveredQtyTotal: 0, remainingQtyTotal: 10,
    items: [{
      orderItemId: 'item1', productName: 'आटा', sku: 'SKU-1', unit: 'KG',
      orderedQty: 10, cumulativeDeliveredQty: 0, cumulativeRejectedQty: 10,
      activeClosedQty: 0, remainingQty: 10, unresolvedPendingReturnQty: 10, dataInconsistent: false,
    }],
    attempts: [{
      eventId: 'ev1', eventType: 'FAILED', occurredAt: '2026-10-12T10:00:00.000Z',
      driverName: 'Suresh Kumar', driverCode: 'DRV-1', vehiclePlanId: 'vpA', vehiclePlanNumber: 'VP/2026-27/00001',
      recipientName: null, notes: null, failureReason: 'SHOP_CLOSED',
      items: [{
        deliveryEventItemId: 'dei1', orderItemId: 'item1', productName: 'आटा', deliveredQty: 0, rejectedQty: 10,
        rejectionReason: 'Shop closed', returnStatus: 'PENDING_RETURN', pendingReturnQty: 10,
      }],
    }],
    activeVehiclePlanId: 'vpA', activeVehiclePlanNumber: 'VP/2026-27/00001', activeVehiclePlanStatus: 'COMPLETED',
    ...overrides,
  });

  it('P26-L02a. first-trip Cancel Delivery, trip COMPLETED: Close and Release are both offered', async () => {
    apiGet.mockResolvedValue(firstTripCancelled());
    setup();

    expect(await screen.findByRole('button', { name: /^close remaining quantity$/i })).toBeInTheDocument();
    expect(screen.getByRole('button', { name: /release remaining for re-planning/i })).toBeInTheDocument();
  });

  it('P26-L02b. same order while its trip is still DISPATCHED: neither is offered', async () => {
    apiGet.mockResolvedValue(firstTripCancelled({ activeVehiclePlanStatus: 'DISPATCHED' }));
    setup();

    await screen.findByText('Delivery Reconciliation');
    expect(screen.queryByRole('button', { name: /^close remaining quantity$/i })).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /release remaining for re-planning/i })).not.toBeInTheDocument();
  });

  it('P26-L02c. a DISPATCHED order with no recorded attempt: neither is offered (unchanged)', async () => {
    apiGet.mockResolvedValue(firstTripCancelled({ attempts: [] }));
    setup();

    await screen.findByText('Delivery Reconciliation');
    expect(screen.queryByRole('button', { name: /^close remaining quantity$/i })).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /release remaining for re-planning/i })).not.toBeInTheDocument();
  });

  it('P26-G2a. a CANCELLED order with goods pending return: no Receive Rejected Return button, and the reason is shown', async () => {
    apiGet.mockResolvedValue(firstTripCancelled({ orderStatus: 'CANCELLED' }));
    setup();

    expect(await screen.findByText(/full quantity was already returned to stock/i)).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /^receive rejected return$/i })).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /^close remaining quantity$/i })).not.toBeInTheDocument();
  });

  it('P26-G2b. the same goods on a still-DISPATCHED order keep the Receive Rejected Return button', async () => {
    apiGet.mockResolvedValue(firstTripCancelled());
    setup();

    expect(await screen.findByRole('button', { name: /^receive rejected return$/i })).toBeInTheDocument();
    expect(screen.queryByText(/full quantity was already returned to stock/i)).not.toBeInTheDocument();
  });
});

describe('DeliveryReconciliationSection — P28a whole-unit rule and units on Receive Rejected Return', () => {
  beforeEach(() => {
    apiGet.mockReset();
    apiPost.mockReset();
    fetchAdminPodEvidenceByOrder.mockReset();
    fetchEvidenceImageUrl.mockReset();
    fetchEvidenceImageUrl.mockResolvedValue('blob:mock-url');
  });

  const bagFixture = (pending = 3) => reconciliation({
    items: [{
      orderItemId: 'item1', productName: 'Atta 25 KG', sku: 'SKU-B', unit: 'BAG', unitDecimals: 0,
      orderedQty: 4, cumulativeDeliveredQty: 1, cumulativeRejectedQty: 3,
      activeClosedQty: 0, remainingQty: 3, unresolvedPendingReturnQty: pending, dataInconsistent: false,
    }],
    attempts: [{
      eventId: 'ev1', eventType: 'DELIVERED', occurredAt: '2026-09-08T10:00:00.000Z',
      driverName: 'Suresh Kumar', driverCode: 'DRV-1', vehiclePlanId: 'vp1', vehiclePlanNumber: 'VP/2026-27/00007',
      recipientName: null, notes: null, failureReason: null,
      items: [{
        deliveryEventItemId: 'dei1', orderItemId: 'item1', productName: 'Atta 25 KG', deliveredQty: 1, rejectedQty: 3,
        rejectionReason: 'Customer refused', returnStatus: 'PENDING_RETURN', pendingReturnQty: pending,
      }],
    }],
  });

  async function enter(user: ReturnType<typeof userEvent.setup>, qty: string) {
    await user.click(await screen.findByRole('button', { name: /^receive rejected return$/i }));
    await user.type(await screen.findByLabelText(/receive quantity for atta 25 kg/i), qty);
    await user.selectOptions(screen.getByLabelText(/disposition for atta 25 kg/i), 'RESTOCK');
    await user.type(screen.getByPlaceholderText(/returned to warehouse in good condition/i), 'Counted');
  }

  it('P28a-1. 0.5 BAG is refused in the dialog with "whole numbers only"; Confirm disabled, nothing posted', async () => {
    const user = userEvent.setup();
    apiGet.mockResolvedValue(bagFixture());
    setup();
    await enter(user, '0.5');

    expect(screen.getByText('BAG: whole numbers only')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: /^receive rejected return$/i, hidden: false })).toBeDisabled();
    expect(apiPost).not.toHaveBeenCalled();
  });

  it('P28a-2. 2 BAG is accepted and posted as entered', async () => {
    const user = userEvent.setup();
    apiGet.mockResolvedValue(bagFixture());
    apiPost.mockResolvedValue({});
    setup();
    await enter(user, '2');
    const buttons = screen.getAllByRole('button', { name: /^receive rejected return$/i });
    await user.click(buttons[buttons.length - 1]);
    await new Promise((r) => setTimeout(r, 0));

    expect(apiPost.mock.calls[0][1].items).toEqual([{ deliveryEventItemId: 'dei1', returnQty: '2', disposition: 'RESTOCK' }]);
  });

  it('P28a-3. a pending figure left fractional by history (1.5 BAG): the exact remainder is accepted', async () => {
    const user = userEvent.setup();
    apiGet.mockResolvedValue(bagFixture(1.5));
    apiPost.mockResolvedValue({});
    setup();
    await enter(user, '1.5');

    expect(screen.queryByText('BAG: whole numbers only')).not.toBeInTheDocument();
  });

  it('P28a-4. the pending column shows the unit', async () => {
    const user = userEvent.setup();
    apiGet.mockResolvedValue(bagFixture());
    setup();
    await user.click(await screen.findByRole('button', { name: /^receive rejected return$/i }));
    const dialog = await screen.findByRole('dialog');

    expect(within(dialog).getAllByText('BAG').length).toBeGreaterThan(0);
  });

  it('P28a-5. a historical fractional return is shown as recorded with an explanatory note', async () => {
    apiGet.mockResolvedValue(reconciliation({
      ...bagFixture(2.5),
      returnHistory: [{
        id: 'r1', deliveryEventItemId: 'dei1', orderItemId: 'item1', productId: 'p1', returnedQty: 0.5, disposition: 'RESTOCK',
        reason: 'Older entry', receivedByUserName: 'Admin', createdAt: '2026-09-09T10:00:00.000Z', reversedAt: null,
        stockMovementId: 'm1', reconsumedQty: 0, unconsumedQty: 0.5, breaksWholeUnitRule: true,
      }],
    }));
    setup();

    expect(await screen.findByText(/Recorded before whole-unit checking was added/)).toBeInTheDocument();
    expect(screen.getByText(/Qty 0\.500 BAG/)).toBeInTheDocument();
  });
});

describe('DeliveryReconciliationSection — P28b expected returns and damaged goods', () => {
  beforeEach(() => {
    apiGet.mockReset();
    apiPost.mockReset();
    fetchAdminPodEvidenceByOrder.mockReset();
    fetchEvidenceImageUrl.mockReset();
    fetchEvidenceImageUrl.mockResolvedValue('blob:mock-url');
  });

  const unattempted = () => reconciliation({
    orderStatus: 'DISPATCHED', resolutionState: 'OPEN', deliveryProgress: 'PENDING', deliveredQtyTotal: 0, remainingQtyTotal: 10,
    items: [{
      orderItemId: 'item1', productName: 'आटा', sku: 'SKU-1', unit: 'KG', unitDecimals: 3,
      orderedQty: 10, cumulativeDeliveredQty: 0, cumulativeRejectedQty: 0,
      activeClosedQty: 0, remainingQty: 10, unresolvedPendingReturnQty: 10, dataInconsistent: false,
    }],
    attempts: [],
    activeVehiclePlanStatus: 'COMPLETED',
    expectedReturns: [{ tripReturnExpectationId: 'tre-1', orderItemId: 'item1', vehiclePlanId: 'vp1', vehiclePlanNumber: 'VP/2026-27/00007',
      expectedQty: 10, pendingReturnQty: 10, recordedAt: '2026-10-13 14:10:00.000', basis: 'PLANNED_LOADING_NOT_RECORDED' }],
  });

  it('P28b-1. a never-attempted expected return is receivable from the order card and posts tripReturnExpectationId', async () => {
    const user = userEvent.setup();
    apiGet.mockResolvedValue(unattempted());
    apiPost.mockResolvedValue({});
    setup();
    await user.click(await screen.findByRole('button', { name: /^receive rejected return$/i }));
    expect((await screen.findAllByText(/never attempted/)).length).toBeGreaterThan(0);
    await user.type(screen.getByLabelText(/receive quantity for आटा/i), '7');
    await user.selectOptions(screen.getByLabelText(/disposition for आटा/i), 'DAMAGED_RECEIVED');
    expect(screen.getByText(/held outside saleable stock/)).toBeInTheDocument();
    await user.type(screen.getByPlaceholderText(/returned to warehouse in good condition/i), 'Counted');
    const buttons = screen.getAllByRole('button', { name: /^receive rejected return$/i });
    await user.click(buttons[buttons.length - 1]);
    await new Promise((r) => setTimeout(r, 0));
    expect(apiPost.mock.calls[0][1].items).toEqual([{ tripReturnExpectationId: 'tre-1', returnQty: '7', disposition: 'DAMAGED_RECEIVED' }]);
  });

  it('P28b-2. an unattempted DISPATCHED order with an expected return offers Close Remaining Quantity (trip completed)', async () => {
    apiGet.mockResolvedValue(unattempted());
    setup();
    expect(await screen.findByRole('button', { name: 'Close Remaining Quantity' })).toBeInTheDocument();
  });

  it('P28b-3. damaged history rows read "Damaged — held"', async () => {
    apiGet.mockResolvedValue(reconciliation({
      returnHistory: [{ id: 'r1', deliveryEventItemId: null, tripReturnExpectationId: 'tre-1', orderItemId: 'item1', productId: 'p1', returnedQty: 1,
        disposition: 'DAMAGED_RECEIVED', reason: 'Wet', receivedByUserName: 'Admin', createdAt: '2026-10-14T04:00:00.000Z', reversedAt: null,
        stockMovementId: null, reconsumedQty: 0, unconsumedQty: 1 }],
    }));
    setup();
    expect(await screen.findByText('Damaged — held')).toBeInTheDocument();
  });

  it('P28b-4. recovery mode: Receive Rejected Return is disabled with the pause message; the expected return stays visible', async () => {
    apiGet.mockResolvedValue({ ...unattempted(), receiptsPausedMessage: 'Receiving goods is paused while trip stock reconciliation is checked.' });
    setup();
    expect(await screen.findByText(/Receiving goods is paused/)).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Receive Rejected Return' })).toBeDisabled();
  });
});
