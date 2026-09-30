import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import * as React from 'react';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi } from 'vitest';

/** Order Detail — Proof of Delivery section — Vehicle Planning Phase 6E3B. */

const apiGet = vi.fn();
vi.mock('@/lib/api', async () => {
  const actual = await vi.importActual<typeof import('@/lib/api')>('@/lib/api');

  return { ...actual, apiGet: (...args: unknown[]) => apiGet(...args) };
});

const fetchAdminPodEvidenceByOrder = vi.fn();
const fetchEvidenceImageUrl = vi.fn();
vi.mock('@/lib/podEvidenceApi', () => ({
  fetchAdminPodEvidenceByOrder: (...args: unknown[]) => fetchAdminPodEvidenceByOrder(...args),
  fetchEvidenceImageUrl: (...args: unknown[]) => fetchEvidenceImageUrl(...args),
}));

const { OrderDetailPage } = await import('@/pages/OrderDetailPage');
const { useAuth } = await import('@/store/auth');

function adminUser() {
  return {
    id: 'u1', tenantId: 't1', name: 'Admin', email: 'admin@sfa.test', phone: null,
    role: 'SUPER_ADMIN' as const, status: 'ACTIVE' as const, avatarUrl: null,
    mustChangePassword: false, salesExecutiveId: null, retailerId: null,
  };
}

function executiveUser() {
  return {
    id: 'u2', tenantId: 't1', name: 'Exec', email: 'exec@sfa.test', phone: null,
    role: 'SALES_EXECUTIVE' as const, status: 'ACTIVE' as const, avatarUrl: null,
    mustChangePassword: false, salesExecutiveId: 'se1', retailerId: null,
  };
}

function order(overrides: Record<string, unknown> = {}) {
  return {
    id: 'o1',
    orderNumber: 'SO/2026-27/00001',
    status: 'DELIVERED',
    source: 'ADMIN',
    orderDate: '2026-09-01T10:00:00Z',
    notes: null,
    cancelReason: null,
    subtotal: 1000, discountAmount: 0, taxableAmount: 1000,
    cgstAmount: 90, sgstAmount: 90, igstAmount: 0, cessAmount: 0, roundOff: 0,
    totalAmount: 1180, totalWeightKg: 10, totalVolumeLtr: 5, totalQuantity: 2,
    paidAmount: 1180, paymentStatus: 'PAID', balance: 0,
    allowedTransitions: [],
    retailer: { id: 'r1', code: 'R001', shopName: 'Test Shop', phone: '9999999999', gstin: null },
    salesExecutive: { employeeCode: 'EMP001', user: { name: 'Test Exec' } },
    placedBy: { name: 'Test Exec' },
    deliveryAddress: null,
    items: [],
    statusHistory: [],
    invoice: null,
    hasPendingRateRequest: false,
    podStatus: 'COMPLETE',
    ...overrides,
  };
}

/** PaymentSection renders alongside ProofOfDeliverySection on this page and
 *  fetches its own /orders/{id}/payments — a single catch-all apiGet mock
 *  would hand it the order object instead and crash on `data.payments`.
 *  DeliveryReconciliationSection (Vehicle Planning Phase 7E1) is the same
 *  situation for its own /orders/{id}/delivery-reconciliation endpoint, and
 *  CreditNoteSection (Vehicle Planning Phase 7G3B) the same again for its
 *  own /orders/{id}/credit-notes endpoint. */
function mockOrderAndPayments(orderData: ReturnType<typeof order>) {
  apiGet.mockImplementation((url: string) => {
    if (url === `/orders/${orderData.id}/payments`) {
      return Promise.resolve({
        orderTotal: orderData.totalAmount as number, received: orderData.paidAmount as number,
        balance: orderData.balance as number, paymentStatus: orderData.paymentStatus, payments: [],
      });
    }

    if (url === `/orders/${orderData.id}/delivery-reconciliation`) {
      return Promise.resolve({
        orderId: orderData.id, orderNumber: orderData.orderNumber as string, orderStatus: orderData.status as string,
        deliveryProgress: 'NONE', resolutionState: 'OPEN',
        orderedQtyTotal: 0, deliveredQtyTotal: 0, closedQtyTotal: 0, remainingQtyTotal: 0,
        items: [], attempts: [], closures: [], dataInconsistencies: [],
        // Vehicle Planning Phase 7F1/7F3 — always arrays on the real API.
        returnHistory: [], returnDataInconsistencies: [],
        activeVehiclePlanId: null, activeVehiclePlanNumber: null, activeVehiclePlanStatus: null,
        releasedForReplanAt: null, releaseReason: null, releasedByUserName: null, releasedFromPlanNumber: null,
      });
    }

    if (url === `/orders/${orderData.id}/credit-notes`) {
      return Promise.resolve({
        orderId: orderData.id, orderNumber: orderData.orderNumber as string,
        invoice: null, items: [],
        totals: {
          creditableQty: 0, creditableTaxableAmount: 0, creditableCgstAmount: 0,
          creditableSgstAmount: 0, creditableIgstAmount: 0, creditableCessAmount: 0, creditableTotalAmount: 0,
        },
        financialPosition: null, inconsistencies: [], creditNotes: [],
      });
    }

    return Promise.resolve(orderData);
  });
}

function setup() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });

  return render(
    <QueryClientProvider client={client}>
      <MemoryRouter initialEntries={['/orders/o1']}>
        <Routes>
          <Route path="/orders/:id" element={<OrderDetailPage />} />
        </Routes>
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

function evidenceResponse(overrides: Record<string, unknown> = {}) {
  return {
    orderId: 'o1', orderNumber: 'SO/2026-27/00001', orderStatus: 'DELIVERED',
    retailer: { id: 'r1', name: 'Test Shop', code: 'R001' }, podStatus: 'COMPLETE',
    events: [{
      eventId: 'ev1', eventType: 'DELIVERED', occurredAt: '2026-09-08T10:00:00.000Z',
      driverName: 'Suresh Kumar', driverCode: 'DRV-1', recipientName: 'Shop Owner',
      notes: 'Left at counter', failureReason: null,
      photoExceptionFlag: false, photoExceptionReason: null,
      signatureExceptionFlag: false, signatureExceptionReason: null,
      planNumber: 'VP/2026-27/00007',
    }],
    evidence: [
      { evidenceId: 'e1', evidenceType: 'DELIVERY_PHOTO', eventId: 'ev1', status: 'ATTACHED', createdAt: 'x', attachedAt: 'x', viewUrl: '/evidence/e1/view' },
      { evidenceId: 'e2', evidenceType: 'SIGNATURE', eventId: 'ev1', status: 'ATTACHED', createdAt: 'x', attachedAt: 'x', viewUrl: '/evidence/e2/view' },
    ],
    ...overrides,
  };
}

describe('OrderDetailPage — Proof of Delivery (Vehicle Planning Phase 6E3B)', () => {
  beforeEach(() => {
    apiGet.mockReset();
    fetchAdminPodEvidenceByOrder.mockReset();
    fetchEvidenceImageUrl.mockReset();
    fetchEvidenceImageUrl.mockResolvedValue('blob:mock-url');
    act(() => { useAuth.setState({ user: adminUser(), status: 'authenticated' }); });
  });

  it('1. non-Delivered order shows the placeholder message, not a badge or button', async () => {
    mockOrderAndPayments(order({ status: 'APPROVED', podStatus: 'NOT_APPLICABLE' }));
    setup();

    expect(await screen.findByText('Proof of Delivery')).toBeInTheDocument();
    expect(screen.getByText(/proof of delivery will be available after delivery/i)).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /view pod/i })).not.toBeInTheDocument();
  });

  it('2. a Delivered order shows the podStatus badge and a "View POD" button', async () => {
    mockOrderAndPayments(order({ podStatus: 'COMPLETE' }));
    setup();

    expect(await screen.findByText('POD Complete')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: /view pod/i })).toBeInTheDocument();
  });

  it('3. Missing POD — badge reads "Missing POD" when podStatus is MISSING', async () => {
    mockOrderAndPayments(order({ podStatus: 'MISSING' }));
    setup();

    expect(await screen.findByText('Missing POD')).toBeInTheDocument();
  });

  it('4. clicking "View POD" opens the full viewer with photo and signature — complete case', async () => {
    const user = userEvent.setup();
    mockOrderAndPayments(order());
    fetchAdminPodEvidenceByOrder.mockResolvedValue(evidenceResponse());
    setup();

    await user.click(await screen.findByRole('button', { name: /view pod/i }));
    const dialog = await screen.findByRole('dialog');
    expect(within(dialog).getByText(/proof of delivery — so\/2026-27\/00001/i)).toBeInTheDocument();
    expect(fetchAdminPodEvidenceByOrder).toHaveBeenCalledWith('o1');
    expect(within(dialog).getByText('Suresh Kumar')).toBeInTheDocument();
    expect(within(dialog).getByText('Shop Owner')).toBeInTheDocument();
    await screen.findAllByRole('img');
  });

  it('5. structured photo/signature exceptions render inside the viewer, labeled "recorded by driver"', async () => {
    const user = userEvent.setup();
    mockOrderAndPayments(order({ podStatus: 'COMPLETE' }));
    fetchAdminPodEvidenceByOrder.mockResolvedValue(evidenceResponse({
      evidence: [],
      events: [{
        eventId: 'ev1', eventType: 'DELIVERED', occurredAt: '2026-09-08T10:00:00.000Z',
        driverName: 'Suresh Kumar', driverCode: 'DRV-1', recipientName: 'Shop Owner', notes: null, failureReason: null,
        photoExceptionFlag: true, photoExceptionReason: 'Camera broken',
        signatureExceptionFlag: true, signatureExceptionReason: 'No signal',
        planNumber: 'VP/2026-27/00007',
      }],
    }));
    setup();

    await user.click(await screen.findByRole('button', { name: /view pod/i }));
    expect(await screen.findByText(/photo not captured/i)).toBeInTheDocument();
    expect(screen.getByText(/recipient unable to sign/i)).toBeInTheDocument();
    expect(screen.getByText(/camera broken/i)).toBeInTheDocument();
    expect(screen.getByText(/no signal/i)).toBeInTheDocument();
    expect(screen.getAllByText(/recorded by driver/i).length).toBeGreaterThan(0);
  });

  it('6. a legacy record (both exception flags null) shows the neutral legacy label', async () => {
    const user = userEvent.setup();
    mockOrderAndPayments(order({ podStatus: 'MISSING' }));
    fetchAdminPodEvidenceByOrder.mockResolvedValue(evidenceResponse({
      podStatus: 'MISSING',
      evidence: [],
      events: [{
        eventId: 'ev1', eventType: 'DELIVERED', occurredAt: '2026-09-08T10:00:00.000Z',
        driverName: 'Suresh Kumar', driverCode: 'DRV-1', recipientName: 'Shop Owner', notes: null, failureReason: null,
        photoExceptionFlag: null, photoExceptionReason: null, signatureExceptionFlag: null, signatureExceptionReason: null,
        planNumber: 'VP/2026-27/00007',
      }],
    }));
    setup();

    await user.click(await screen.findByRole('button', { name: /view pod/i }));
    expect(await screen.findByText(/legacy delivery record/i)).toBeInTheDocument();
  });

  it('7. historical / no-active-plan order — the viewer still resolves and shows the historical plan number', async () => {
    const user = userEvent.setup();
    mockOrderAndPayments(order({ podStatus: 'PARTIAL' }));
    fetchAdminPodEvidenceByOrder.mockResolvedValue(evidenceResponse({
      podStatus: 'PARTIAL',
      evidence: [{ evidenceId: 'e1', evidenceType: 'DELIVERY_PHOTO', eventId: 'ev1', status: 'ATTACHED', createdAt: 'x', attachedAt: 'x', viewUrl: '/evidence/e1/view' }],
    }));
    setup();

    await user.click(await screen.findByRole('button', { name: /view pod/i }));
    const dialog = await screen.findByRole('dialog');
    // Fetched by orderId alone — no planId is ever known by, or required
    // from, Order Detail (see ProofOfDeliverySection/PodEvidenceViewer's
    // own order-only mode).
    expect(fetchAdminPodEvidenceByOrder).toHaveBeenCalledWith('o1');
    expect(within(dialog).getByText('VP/2026-27/00007')).toBeInTheDocument();
  });

  it('8. a non-Admin user never sees the Proof of Delivery section at all', async () => {
    act(() => { useAuth.setState({ user: executiveUser(), status: 'authenticated' }); });
    mockOrderAndPayments(order());
    setup();

    await screen.findByText('SO/2026-27/00001');
    expect(screen.queryByText('Proof of Delivery')).not.toBeInTheDocument();
  });
});
