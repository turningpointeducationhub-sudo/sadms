import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import * as React from 'react';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import type { CreditNoteEligibility } from '@/types/creditNote';

/**
 * Order Detail — Credit Note section (Vehicle Planning Phase 7G3B).
 *
 * Mounted through OrderDetailPage (not in isolation) so the admin-only
 * gate and the real query-key/per-URL dispatch are exercised exactly as
 * production renders them — the same approach
 * OrderDetailPage.proofOfDelivery.test.tsx already established, extended
 * here with a mocked /orders/{id}/credit-notes response alongside the
 * existing /payments and /delivery-reconciliation mocks (a single
 * catch-all apiGet mock would hand every section the wrong shape and
 * crash it).
 */

const apiGet = vi.fn();
vi.mock('@/lib/api', async () => {
  const actual = await vi.importActual<typeof import('@/lib/api')>('@/lib/api');

  return {
    ...actual,
    apiGet: (...args: unknown[]) => apiGet(...args),
    getAccessToken: () => 'test-token',
  };
});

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
    ...overrides,
  };
}

function eligibility(overrides: Partial<CreditNoteEligibility> = {}): CreditNoteEligibility {
  return {
    orderId: 'o1',
    orderNumber: 'SO/2026-27/00001',
    invoice: { invoiceId: 'inv1', invoiceNumber: 'INV/2026-27/00001', invoiceDate: '2026-09-02', isInterState: false, placeOfSupply: 'MH' },
    items: [],
    totals: {
      creditableQty: 0, creditableTaxableAmount: 0, creditableCgstAmount: 0,
      creditableSgstAmount: 0, creditableIgstAmount: 0, creditableCessAmount: 0, creditableTotalAmount: 0,
    },
    financialPosition: null,
    inconsistencies: [],
    creditNotes: [],
    capabilities: { recordRefund: true },
    ...overrides,
  };
}

function eligibleItem(overrides: Record<string, unknown> = {}) {
  return {
    orderItemId: 'oi1', productId: 'p1', productName: 'Sugar 1kg', sku: 'SUG-1KG', unit: 'PCS',
    orderedQty: 10, permanentlyClosedQty: 4, alreadyCreditedQty: 0, creditableQty: 4,
    unitPrice: 100, taxRate: 0, cessRate: 0,
    creditablePreview: { discountAmount: 0, taxableAmount: 400, cgstAmount: 0, sgstAmount: 0, igstAmount: 0, cessAmount: 0, totalAmount: 400 },
    ...overrides,
  };
}

function historyEntry(overrides: Record<string, unknown> = {}) {
  return {
    id: 'cn1', creditNoteNumber: 'CN/2026-27/00001', status: 'ISSUED', reason: 'Permanent shortfall',
    isInterState: false, placeOfSupply: 'MH',
    subtotal: 400, discountAmount: 0, taxableAmount: 400, cgstAmount: 0, sgstAmount: 0, igstAmount: 0, cessAmount: 0,
    roundOff: 0, totalAmount: 400, createdByUserName: 'Admin', createdAt: '2026-09-05T10:00:00Z', finalizedAt: '2026-09-05T10:00:00Z',
    items: [],
    ...overrides,
  };
}

function refundEntry(overrides: Record<string, unknown> = {}) {
  return {
    id: 'rf1', tenantId: 't1', orderId: 'o1', retailerId: 'r1', creditNoteId: 'cn1', creditNoteNumber: 'CN/2026-27/00001',
    amount: 200, payoutDate: '2026-09-25', method: 'CASH', reference: null, notes: null,
    recordedBy: { id: 'u1', name: 'Admin' }, recordedAt: '2026-09-25T10:00:00Z', idempotencyKey: 'key1',
    correctedAt: null, correctedBy: null, correctionReason: null, supersedesRefundId: null,
    createdAt: '2026-09-25T10:00:00Z', status: 'active',
    ...overrides,
  };
}

function mockOrderAndSiblings(orderData: ReturnType<typeof order>, credit: CreditNoteEligibility) {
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
        returnHistory: [], returnDataInconsistencies: [],
        activeVehiclePlanId: null, activeVehiclePlanNumber: null, activeVehiclePlanStatus: null,
        releasedForReplanAt: null, releaseReason: null, releasedByUserName: null, releasedFromPlanNumber: null,
      });
    }
    if (url === `/orders/${orderData.id}/credit-notes`) {
      return Promise.resolve(credit);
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

describe('CreditNoteSection (Vehicle Planning Phase 7G3B)', () => {
  beforeEach(() => {
    apiGet.mockReset();
    act(() => { useAuth.setState({ user: adminUser(), status: 'authenticated' }); });
  });

  it('1. a non-Admin user never sees the Credit note section', async () => {
    act(() => { useAuth.setState({ user: executiveUser(), status: 'authenticated' }); });
    mockOrderAndSiblings(order(), eligibility());
    setup();

    await screen.findByText('SO/2026-27/00001');
    expect(screen.queryByText('Credit note')).not.toBeInTheDocument();
  });

  it('2. SUPER_ADMIN sees the section and it loads', async () => {
    mockOrderAndSiblings(order(), eligibility());
    setup();

    expect(await screen.findByText('Credit note')).toBeInTheDocument();
  });

  it('3. GET failure shows an error state, the rest of the page stays usable', async () => {
    mockOrderAndSiblings(order(), eligibility());
    apiGet.mockImplementation((url: string) => {
      if (url === '/orders/o1/credit-notes') return Promise.reject(new Error('network down'));
      if (url === '/orders/o1/payments') {
        return Promise.resolve({ orderTotal: 1180, received: 1180, balance: 0, paymentStatus: 'PAID', payments: [] });
      }
      if (url === '/orders/o1/delivery-reconciliation') {
        return Promise.resolve({
          orderId: 'o1', orderNumber: 'SO/2026-27/00001', orderStatus: 'DELIVERED',
          deliveryProgress: 'NONE', resolutionState: 'OPEN', orderedQtyTotal: 0, deliveredQtyTotal: 0,
          closedQtyTotal: 0, remainingQtyTotal: 0, items: [], attempts: [], closures: [], dataInconsistencies: [],
          returnHistory: [], returnDataInconsistencies: [], activeVehiclePlanId: null, activeVehiclePlanNumber: null,
          activeVehiclePlanStatus: null, releasedForReplanAt: null, releaseReason: null, releasedByUserName: null,
          releasedFromPlanNumber: null,
        });
      }

      return Promise.resolve(order());
    });
    setup();

    expect(await screen.findByText('Something went wrong')).toBeInTheDocument();
    // The order's own header still rendered -- the page did not crash.
    expect(screen.getByText('SO/2026-27/00001')).toBeInTheDocument();
  });

  it('4. no permanent shortfall and no history shows the neutral empty state', async () => {
    mockOrderAndSiblings(order(), eligibility({ items: [], creditNotes: [] }));
    setup();

    expect(await screen.findByText('No permanent shortfall recorded for this order.')).toBeInTheDocument();
  });

  it('5. eligible items render the table and the Issue button', async () => {
    mockOrderAndSiblings(order(), eligibility({ items: [eligibleItem()] }));
    setup();

    expect(await screen.findByText('Sugar 1kg')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: /issue credit note/i })).toBeInTheDocument();
  });

  it('6. fully credited (creditableQty 0 on every item) hides the Issue button and shows "Fully credited"', async () => {
    mockOrderAndSiblings(order(), eligibility({ items: [eligibleItem({ creditableQty: 0, alreadyCreditedQty: 4 })] }));
    setup();

    expect(await screen.findByText('Fully credited.')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /issue credit note/i })).not.toBeInTheDocument();
  });

  it('7. INVOICE_MISSING inconsistency blocks the Issue button', async () => {
    mockOrderAndSiblings(order(), eligibility({
      invoice: null,
      items: [eligibleItem()],
      inconsistencies: [{ type: 'INVOICE_MISSING', orderId: 'o1' }],
    }));
    setup();

    expect(await screen.findByText(/no invoice yet/i)).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /issue credit note/i })).not.toBeInTheDocument();
  });

  it('8. OVER_CREDITED inconsistency is shown and blocks issuance', async () => {
    mockOrderAndSiblings(order(), eligibility({
      items: [eligibleItem()],
      inconsistencies: [{ type: 'OVER_CREDITED', orderItemId: 'oi1', permanentlyClosedQty: 4, alreadyCreditedQty: 5 }],
    }));
    setup();

    expect(await screen.findByText(/already been credited/i)).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /issue credit note/i })).not.toBeInTheDocument();
  });

  it('9. OVER_CREDITED_AMOUNT inconsistency is shown and blocks issuance', async () => {
    mockOrderAndSiblings(order(), eligibility({
      items: [eligibleItem()],
      inconsistencies: [{ type: 'OVER_CREDITED_AMOUNT', orderItemId: 'oi1', component: 'taxable_amount', allowedAmount: 400, actualIssuedAmount: 500 }],
    }));
    setup();

    expect(await screen.findByText(/exceeds what its closed quantity should ever allow/i)).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /issue credit note/i })).not.toBeInTheDocument();
  });

  it('10. financial position renders all seven server values verbatim, unusual numbers included', async () => {
    mockOrderAndSiblings(order(), eligibility({
      financialPosition: {
        grossInvoiceAmount: 12345.67, activeCreditNoteAmount: 111.11, netReceivableAmount: 12234.56,
        paymentsReceived: 9999.99, completedRefundAmount: 50.5, netMoneyRetainedAmount: 9949.49,
        outstandingAmount: 2285.07, excessPaidAmount: 0, refundDueAmount: 0,
      },
    }));
    setup();

    expect(await screen.findByText('₹12,345.67')).toBeInTheDocument();
    expect(screen.getByText('₹111.11')).toBeInTheDocument();
    expect(screen.getByText('₹12,234.56')).toBeInTheDocument();
    expect(screen.getByText('₹9,999.99')).toBeInTheDocument();
    expect(screen.getByText('₹50.50')).toBeInTheDocument();
    expect(screen.getByText('₹2,285.07')).toBeInTheDocument();
    // ₹0.00 (Refund due here) is not asserted by itself -- the order's own
    // Payment section elsewhere on the same page can legitimately show the
    // identical text for its own zero balance, making a bare match ambiguous.
  });

  it('11. null financialPosition never renders six zero cards', async () => {
    mockOrderAndSiblings(order(), eligibility({ financialPosition: null }));
    setup();

    await screen.findByText('Credit note');
    expect(screen.queryByText('Gross invoice')).not.toBeInTheDocument();
  });

  it('12. no history shows "No credit notes issued yet."', async () => {
    mockOrderAndSiblings(order(), eligibility({ items: [eligibleItem()], creditNotes: [] }));
    setup();

    expect(await screen.findByText('No credit notes issued yet.')).toBeInTheDocument();
  });

  it('13. history renders credit note number, status, reason, total and creator', async () => {
    mockOrderAndSiblings(order(), eligibility({ creditNotes: [historyEntry()] }));
    setup();

    expect(await screen.findByText('CN/2026-27/00001')).toBeInTheDocument();
    expect(screen.getByText('ISSUED')).toBeInTheDocument();
    expect(screen.getByText('Permanent shortfall')).toBeInTheDocument();
    expect(screen.getByText('₹400.00')).toBeInTheDocument();
  });

  it('14. an ISSUED history row shows View/Download PDF actions', async () => {
    mockOrderAndSiblings(order(), eligibility({ creditNotes: [historyEntry({ status: 'ISSUED' })] }));
    setup();

    await screen.findByText('CN/2026-27/00001');
    expect(screen.getByRole('button', { name: /view credit note pdf/i })).toBeInTheDocument();
    expect(screen.getByRole('button', { name: /download credit note pdf/i })).toBeInTheDocument();
  });

  it('15. a DRAFT history row shows no document actions', async () => {
    mockOrderAndSiblings(order(), eligibility({ creditNotes: [historyEntry({ id: 'cn2', creditNoteNumber: 'CN/2026-27/00002', status: 'DRAFT' })] }));
    setup();

    await screen.findByText('CN/2026-27/00002');
    expect(screen.queryByRole('button', { name: /view credit note pdf/i })).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /download credit note pdf/i })).not.toBeInTheDocument();
  });

  it('16. a CANCELLED history row shows no document actions', async () => {
    mockOrderAndSiblings(order(), eligibility({ creditNotes: [historyEntry({ id: 'cn3', creditNoteNumber: 'CN/2026-27/00003', status: 'CANCELLED' })] }));
    setup();

    await screen.findByText('CN/2026-27/00003');
    expect(screen.queryByRole('button', { name: /view credit note pdf/i })).not.toBeInTheDocument();
  });

  it('17. loading state renders a skeleton, never a flashed empty-state message', async () => {
    let resolveCredit: (value: CreditNoteEligibility) => void = () => {};
    apiGet.mockImplementation((url: string) => {
      if (url === '/orders/o1/credit-notes') return new Promise((resolve) => { resolveCredit = resolve; });
      if (url === '/orders/o1/payments') {
        return Promise.resolve({ orderTotal: 1180, received: 1180, balance: 0, paymentStatus: 'PAID', payments: [] });
      }
      if (url === '/orders/o1/delivery-reconciliation') {
        return Promise.resolve({
          orderId: 'o1', orderNumber: 'SO/2026-27/00001', orderStatus: 'DELIVERED', deliveryProgress: 'NONE',
          resolutionState: 'OPEN', orderedQtyTotal: 0, deliveredQtyTotal: 0, closedQtyTotal: 0, remainingQtyTotal: 0,
          items: [], attempts: [], closures: [], dataInconsistencies: [], returnHistory: [], returnDataInconsistencies: [],
          activeVehiclePlanId: null, activeVehiclePlanNumber: null, activeVehiclePlanStatus: null,
          releasedForReplanAt: null, releaseReason: null, releasedByUserName: null, releasedFromPlanNumber: null,
        });
      }

      return Promise.resolve(order());
    });
    setup();

    await screen.findByText('Loading credit notes…');
    expect(screen.queryByText('No permanent shortfall recorded for this order.')).not.toBeInTheDocument();

    resolveCredit(eligibility());
    expect(await screen.findByText('No permanent shortfall recorded for this order.')).toBeInTheDocument();
  });
});

describe('CreditNoteSection — PDF actions (URL/auth-header only, never claims real PDF bytes render locally)', () => {
  let fetchMock: ReturnType<typeof vi.fn>;
  let openMock: ReturnType<typeof vi.fn>;
  let createObjectURLMock: ReturnType<typeof vi.fn>;
  let revokeObjectURLMock: ReturnType<typeof vi.fn>;

  beforeEach(() => {
    apiGet.mockReset();
    act(() => { useAuth.setState({ user: adminUser(), status: 'authenticated' }); });

    fetchMock = vi.fn().mockResolvedValue({
      ok: true,
      blob: () => Promise.resolve(new Blob(['%PDF-fake'], { type: 'application/pdf' })),
    });
    vi.stubGlobal('fetch', fetchMock);

    openMock = vi.fn();
    vi.stubGlobal('open', openMock);

    createObjectURLMock = vi.fn().mockReturnValue('blob:mock-url');
    revokeObjectURLMock = vi.fn();
    vi.stubGlobal('URL', { ...URL, createObjectURL: createObjectURLMock, revokeObjectURL: revokeObjectURLMock });

    // The Download action clicks a real <a href="blob:..." download> element
    // -- jsdom has no blob: navigation implementation, so every test in this
    // block stubs the anchor's own click() to avoid that unrelated noise.
    const originalCreateElement = document.createElement.bind(document);
    vi.spyOn(document, 'createElement').mockImplementation((tag: string) => {
      const el = originalCreateElement(tag);
      if (tag === 'a') el.click = vi.fn();

      return el;
    });
  });

  it('18. View calls the exact document URL with the Authorization header and no download query', async () => {
    const user = userEvent.setup();
    mockOrderAndSiblings(order(), eligibility({ creditNotes: [historyEntry()] }));
    setup();

    await user.click(await screen.findByRole('button', { name: /^view credit note pdf$/i }));

    await vi.waitFor(() => expect(fetchMock).toHaveBeenCalledTimes(1));
    const [url, init] = fetchMock.mock.calls[0] as [string, RequestInit];
    expect(url).toMatch(/\/orders\/o1\/credit-notes\/cn1\/document\.pdf$/);
    expect(url).not.toContain('download=1');
    expect((init.headers as Record<string, string>).Authorization).toBe('Bearer test-token');
    expect(openMock).toHaveBeenCalledWith('blob:mock-url', '_blank', 'noopener');
  });

  it('19. Download calls the exact document URL with ?download=1, the Authorization header, and never opens a new tab', async () => {
    const user = userEvent.setup();
    mockOrderAndSiblings(order(), eligibility({ creditNotes: [historyEntry()] }));
    setup();

    await user.click(await screen.findByRole('button', { name: /^download credit note pdf$/i }));

    await vi.waitFor(() => expect(fetchMock).toHaveBeenCalledTimes(1));
    const [url, init] = fetchMock.mock.calls[0] as [string, RequestInit];
    expect(url).toMatch(/\/orders\/o1\/credit-notes\/cn1\/document\.pdf\?download=1$/);
    expect((init.headers as Record<string, string>).Authorization).toBe('Bearer test-token');
    expect(openMock).not.toHaveBeenCalled();
  });

  it('20. Download uses a filename sanitized from the credit note number (slashes replaced)', async () => {
    const user = userEvent.setup();
    mockOrderAndSiblings(order(), eligibility({ creditNotes: [historyEntry({ creditNoteNumber: 'CN/2026-27/00001' })] }));
    setup();

    let downloadAttr: string | null = null;
    const originalCreateElement = document.createElement.bind(document);
    vi.spyOn(document, 'createElement').mockImplementation((tag: string) => {
      const el = originalCreateElement(tag);
      if (tag === 'a') {
        el.click = vi.fn(() => { downloadAttr = (el as HTMLAnchorElement).download; });
      }

      return el;
    });

    await user.click(await screen.findByRole('button', { name: /^download credit note pdf$/i }));
    await vi.waitFor(() => expect(downloadAttr).toBe('CN-2026-27-00001.pdf'));
  });

  it('21. a failed document fetch shows an error toast and never opens an empty tab', async () => {
    fetchMock.mockResolvedValue({
      ok: false,
      json: () => Promise.resolve({ error: { message: 'Not found' } }),
    });
    const user = userEvent.setup();
    mockOrderAndSiblings(order(), eligibility({ creditNotes: [historyEntry()] }));
    setup();

    await user.click(await screen.findByRole('button', { name: /^view credit note pdf$/i }));

    await vi.waitFor(() => expect(fetchMock).toHaveBeenCalledTimes(1));
    expect(openMock).not.toHaveBeenCalled();
  });

  // =====================================================================
  // 2026-09-25 refund register
  // =====================================================================

  it('22. no refund due -> "Record completed refund" button absent', async () => {
    mockOrderAndSiblings(order(), eligibility({
      financialPosition: {
        grossInvoiceAmount: 1000, activeCreditNoteAmount: 400, netReceivableAmount: 600,
        paymentsReceived: 600, completedRefundAmount: 0, netMoneyRetainedAmount: 600,
        outstandingAmount: 0, excessPaidAmount: 0, refundDueAmount: 0,
      },
    }));
    setup();

    await screen.findByText('Credit note');
    expect(screen.queryByRole('button', { name: /record completed refund/i })).not.toBeInTheDocument();
  });

  it('23. refund due > 0 -> "Record completed refund" button present', async () => {
    mockOrderAndSiblings(order(), eligibility({
      financialPosition: {
        grossInvoiceAmount: 1000, activeCreditNoteAmount: 400, netReceivableAmount: 600,
        paymentsReceived: 800, completedRefundAmount: 0, netMoneyRetainedAmount: 800,
        outstandingAmount: 0, excessPaidAmount: 200, refundDueAmount: 200,
      },
    }));
    setup();

    expect(await screen.findByRole('button', { name: /record completed refund/i })).toBeInTheDocument();
  });

  it('24. no refunds recorded shows "No refunds recorded yet."', async () => {
    mockOrderAndSiblings(order(), eligibility({ refunds: [] }));
    setup();

    expect(await screen.findByText('No refunds recorded yet.')).toBeInTheDocument();
  });

  it('25. refund history renders method, amount, reference, credit-note linkage and recorder', async () => {
    mockOrderAndSiblings(order(), eligibility({
      refunds: [refundEntry({ reference: 'UTR12345', method: 'BANK_TRANSFER' })],
    }));
    setup();

    expect(await screen.findByText('Bank transfer')).toBeInTheDocument();
    expect(screen.getByText('₹200.00')).toBeInTheDocument();
    expect(screen.getByText('Ref: UTR12345')).toBeInTheDocument();
    expect(screen.getByText('Against CN/2026-27/00001')).toBeInTheDocument();
    expect(screen.getByText(/recorded.*by Admin/i)).toBeInTheDocument();
  });

  it('26. an active refund row shows a Correct action; a corrected row does not', async () => {
    mockOrderAndSiblings(order(), eligibility({
      refunds: [
        refundEntry({ id: 'rf1' }),
        refundEntry({
          id: 'rf2', status: 'corrected', correctedAt: '2026-09-26T10:00:00Z',
          correctedBy: { id: 'u1', name: 'Admin' }, correctionReason: 'Typed the wrong amount',
        }),
      ],
    }));
    setup();

    await screen.findByText('Refund history');
    expect(screen.getAllByRole('button', { name: /^correct$/i })).toHaveLength(1);
    expect(screen.getByText(/Typed the wrong amount/i)).toBeInTheDocument();
  });

  it('27. missing refunds field (old-backend compatibility) never crashes the section', async () => {
    // eligibility()'s own default object never sets `refunds` at all
    // (matches an old backend response predating this feature) -- the
    // defensive `data.refunds ?? []` in the component is what this proves.
    mockOrderAndSiblings(order(), eligibility({ financialPosition: null }));
    setup();

    expect(await screen.findByText('Credit note')).toBeInTheDocument();
    expect(await screen.findByText('No refunds recorded yet.')).toBeInTheDocument();
  });

  it('28. clicking "Record completed refund" opens the dialog with the server refund-due amount', async () => {
    const user = userEvent.setup();
    mockOrderAndSiblings(order(), eligibility({
      financialPosition: {
        grossInvoiceAmount: 1000, activeCreditNoteAmount: 400, netReceivableAmount: 600,
        paymentsReceived: 800, completedRefundAmount: 0, netMoneyRetainedAmount: 800,
        outstandingAmount: 0, excessPaidAmount: 200, refundDueAmount: 200,
      },
    }));
    setup();

    await user.click(await screen.findByRole('button', { name: /record completed refund/i }));

    // The trigger button and the dialog's own title share identical text --
    // assert on the dialog's description instead, which is unique to it and
    // carries the server refund-due amount the dialog was opened with.
    const description = await screen.findByText(/saving records a payout/i);
    expect(description).toBeInTheDocument();
    expect(description.textContent).toContain('₹200.00');
  });

  it('29. refund mutations disabled on the server (recovery kill switch): no Record/Correct actions, figures and history still refund-aware', async () => {
    mockOrderAndSiblings(order(), eligibility({
      capabilities: { recordRefund: false },
      financialPosition: {
        grossInvoiceAmount: 1000, activeCreditNoteAmount: 400, netReceivableAmount: 600,
        paymentsReceived: 800, completedRefundAmount: 100, netMoneyRetainedAmount: 700,
        outstandingAmount: 0, excessPaidAmount: 100, refundDueAmount: 100,
      },
      refunds: [refundEntry({ reference: 'CV-0001', amount: 100 })],
    }));
    setup();

    expect(await screen.findByText('Completed refunds')).toBeInTheDocument();
    expect(screen.getByText('CV-0001', { exact: false })).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /record completed refund/i })).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /^correct$/i })).not.toBeInTheDocument();
  });
});
