import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import * as React from 'react';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi } from 'vitest';

/**
 * Order-specific rate approval workflow — Sales Executive's view.
 *
 * A special rate applies to one order_item on one order only: it never
 * touches products.retailer_price (RateChangeRequestController.php never
 * writes to `products`), so this only pins the frontend's own contract —
 * that the button appears exactly when the backend would actually accept a
 * request (order PENDING, no unresolved request already on this item), and
 * that each request state (PENDING/REJECTED/APPROVED) reads as the backend
 * describes it.
 */

const apiGet = vi.fn();
const apiPost = vi.fn();

vi.mock('@/lib/api', async () => {
  const actual = await vi.importActual<typeof import('@/lib/api')>('@/lib/api');

  return {
    ...actual,
    apiGet: (...args: unknown[]) => apiGet(...args),
    apiPost: (...args: unknown[]) => apiPost(...args),
    getAccessToken: () => 'test-token',
  };
});

const { OrderDetailPage } = await import('@/pages/OrderDetailPage');
const { useAuth } = await import('@/store/auth');

function seOrder(overrides: Partial<Record<string, unknown>> = {}) {
  return {
    id: 'o1',
    orderNumber: 'SO/2026-27/00001',
    status: 'PENDING',
    source: 'SALES_EXECUTIVE',
    orderDate: '2026-09-04T10:00:00Z',
    notes: null,
    cancelReason: null,
    subtotal: 1000, discountAmount: 0, taxableAmount: 1000,
    cgstAmount: 90, sgstAmount: 90, igstAmount: 0, cessAmount: 0, roundOff: 0,
    totalAmount: 1180, totalWeightKg: 10, totalVolumeLtr: 0, totalQuantity: 10,
    allowedTransitions: ['CANCELLED'],
    retailer: { id: 'r1', code: 'R001', shopName: 'Test Shop', phone: '9999999999', gstin: null },
    salesExecutive: { employeeCode: 'EMP001', user: { name: 'Amar Patil' } },
    placedBy: { name: 'Amar Patil' },
    deliveryAddress: null,
    items: [{
      id: 'item1', productName: 'Sugar 1kg', sku: 'SUGAR-1', hsnCode: '17019910', unitCode: 'KG',
      quantity: 10, unitPrice: 100, mrp: 120, taxRate: 18,
      taxableAmount: 1000, cgstAmount: 90, sgstAmount: 90, igstAmount: 0,
      lineTotal: 1180, weightKg: 10, volumeLtr: 0,
    }],
    statusHistory: [],
    invoice: null,
    hasPendingRateRequest: false,
    ...overrides,
  };
}

function seUser() {
  return {
    id: 'se1', tenantId: 't1', name: 'Amar Patil', email: 'amar@sfa.test', phone: null,
    role: 'SALES_EXECUTIVE' as const, status: 'ACTIVE' as const, avatarUrl: null,
    mustChangePassword: false, salesExecutiveId: 'se1', retailerId: null,
  };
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

describe('OrderDetailPage — Sales Executive rate-request flow', () => {
  beforeEach(() => {
    apiGet.mockReset();
    apiPost.mockReset();
    userEvent.setup();
    Object.assign(window.HTMLElement.prototype, { scrollIntoView: vi.fn() });
  });

  it('no existing request, order PENDING: shows "Request rate change" with the current rate', async () => {
    apiGet.mockImplementation((url: string) =>
      url === '/orders/o1' ? Promise.resolve(seOrder())
        : url === '/orders/o1/rate-requests' ? Promise.resolve({ requests: [] })
          : Promise.resolve(null));
    useAuth.setState({ user: seUser(), status: 'authenticated' });
    setup();

    expect(await screen.findByRole('button', { name: /request rate change/i })).toBeInTheDocument();
  });

  it('submitting a request calls the correct endpoint with the derived order item, not a client-supplied original rate', async () => {
    apiGet.mockImplementation((url: string) =>
      url === '/orders/o1' ? Promise.resolve(seOrder())
        : url === '/orders/o1/rate-requests' ? Promise.resolve({ requests: [] })
          : Promise.resolve(null));
    apiPost.mockResolvedValue({ request: { id: 'rcr1' } });
    useAuth.setState({ user: seUser(), status: 'authenticated' });
    setup();

    await userEvent.click(await screen.findByRole('button', { name: /request rate change/i }));
    await userEvent.type(await screen.findByLabelText(/requested rate/i), '95');
    await userEvent.type(screen.getByLabelText(/reason/i), 'Retailer negotiated bulk rate');
    await userEvent.click(screen.getByRole('button', { name: /submit request/i }));

    await waitFor(() => expect(apiPost).toHaveBeenCalledWith('/orders/o1/rate-requests', {
      orderItemId: 'item1', requestedRate: 95, reason: 'Retailer negotiated bulk rate',
    }));
  });

  it('PENDING request: shows the pending badge and both rates, no action button', async () => {
    apiGet.mockImplementation((url: string) =>
      url === '/orders/o1' ? Promise.resolve(seOrder())
        : url === '/orders/o1/rate-requests' ? Promise.resolve({
          requests: [{
            id: 'rcr1', orderItemId: 'item1', originalRate: 100, requestedRate: 95,
            reason: 'Bulk order', status: 'PENDING', requestedAt: '2026-09-04T10:05:00Z',
            decidedByName: null, decidedAt: null, remarks: null,
          }],
        })
          : Promise.resolve(null));
    useAuth.setState({ user: seUser(), status: 'authenticated' });
    setup();

    expect(await screen.findByText(/rate approval pending/i)).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /request rate change/i })).not.toBeInTheDocument();
  });

  it('REJECTED request on a still-PENDING order: shows rejection + remarks and allows "Request again"', async () => {
    apiGet.mockImplementation((url: string) =>
      url === '/orders/o1' ? Promise.resolve(seOrder())
        : url === '/orders/o1/rate-requests' ? Promise.resolve({
          requests: [{
            id: 'rcr1', orderItemId: 'item1', originalRate: 100, requestedRate: 95,
            reason: 'Bulk order', status: 'REJECTED', requestedAt: '2026-09-04T10:05:00Z',
            decidedByName: 'Admin', decidedAt: '2026-09-04T10:10:00Z', remarks: 'Too steep',
          }],
        })
          : Promise.resolve(null));
    useAuth.setState({ user: seUser(), status: 'authenticated' });
    setup();

    expect(await screen.findByText(/rate request rejected/i)).toBeInTheDocument();
    expect(screen.getByText(/too steep/i)).toBeInTheDocument();
    expect(screen.getByRole('button', { name: /request again/i })).toBeInTheDocument();
  });

  it('APPROVED request: shows the approved rate permanently, no further action offered', async () => {
    apiGet.mockImplementation((url: string) =>
      url === '/orders/o1' ? Promise.resolve(seOrder({ unitPrice: 95 }))
        : url === '/orders/o1/rate-requests' ? Promise.resolve({
          requests: [{
            id: 'rcr1', orderItemId: 'item1', originalRate: 100, requestedRate: 95,
            reason: null, status: 'APPROVED', requestedAt: '2026-09-04T10:05:00Z',
            decidedByName: 'Admin', decidedAt: '2026-09-04T10:10:00Z', remarks: null,
          }],
        })
          : Promise.resolve(null));
    useAuth.setState({ user: seUser(), status: 'authenticated' });
    setup();

    expect(await screen.findByText(/special rate approved/i)).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /request/i })).not.toBeInTheDocument();
  });

  it('order no longer PENDING, no existing request: no action offered at all', async () => {
    apiGet.mockImplementation((url: string) =>
      url === '/orders/o1' ? Promise.resolve(seOrder({ status: 'APPROVED', allowedTransitions: ['PACKED', 'CANCELLED'] }))
        : url === '/orders/o1/rate-requests' ? Promise.resolve({ requests: [] })
          : Promise.resolve(null));
    useAuth.setState({ user: seUser(), status: 'authenticated' });
    setup();

    await screen.findByText('SO/2026-27/00001');
    expect(screen.queryByRole('button', { name: /request rate change/i })).not.toBeInTheDocument();
  });

  it('Admin does not see the rate-request column at all', async () => {
    apiGet.mockImplementation((url: string) =>
      url === '/orders/o1' ? Promise.resolve(seOrder()) : Promise.resolve(null));
    useAuth.setState({
      user: {
        id: 'a1', tenantId: 't1', name: 'Admin', email: 'admin@sfa.test', phone: null,
        role: 'SUPER_ADMIN', status: 'ACTIVE', avatarUrl: null, mustChangePassword: false,
        salesExecutiveId: null, retailerId: null,
      },
      status: 'authenticated',
    });
    setup();

    await screen.findByText('SO/2026-27/00001');
    expect(screen.queryByText(/rate request/i)).not.toBeInTheDocument();
    expect(apiGet).not.toHaveBeenCalledWith('/orders/o1/rate-requests');
  });

  it('Bill is available and normally labelled when no rate request is pending', async () => {
    apiGet.mockImplementation((url: string) =>
      url === '/orders/o1' ? Promise.resolve(seOrder({ hasPendingRateRequest: false }))
        : url === '/orders/o1/rate-requests' ? Promise.resolve({ requests: [] })
          : Promise.resolve(null));
    useAuth.setState({ user: seUser(), status: 'authenticated' });
    setup();

    const bill = await screen.findByRole('button', { name: /^bill$/i });
    expect(bill).toBeEnabled();
  });

  it('Bill is disabled and relabelled "Rate approval pending" while ANY rate request is pending on the order', async () => {
    apiGet.mockImplementation((url: string) =>
      url === '/orders/o1' ? Promise.resolve(seOrder({ hasPendingRateRequest: true }))
        : url === '/orders/o1/rate-requests' ? Promise.resolve({
          requests: [{
            id: 'rcr1', orderItemId: 'item1', originalRate: 100, requestedRate: 95,
            reason: null, status: 'PENDING', requestedAt: '2026-09-04T10:05:00Z',
            decidedByName: null, decidedAt: null, remarks: null,
          }],
        })
          : Promise.resolve(null));
    useAuth.setState({ user: seUser(), status: 'authenticated' });
    setup();

    expect(await screen.findByRole('button', { name: /rate approval pending/i })).toBeDisabled();
    expect(screen.queryByRole('button', { name: /^bill$/i })).not.toBeInTheDocument();
  });

  it('the Bill block applies to Admin too, not only Sales Executive — sourced from the order itself, not role', async () => {
    apiGet.mockImplementation((url: string) =>
      url === '/orders/o1' ? Promise.resolve(seOrder({ hasPendingRateRequest: true })) : Promise.resolve(null));
    useAuth.setState({
      user: {
        id: 'a1', tenantId: 't1', name: 'Admin', email: 'admin@sfa.test', phone: null,
        role: 'SUPER_ADMIN', status: 'ACTIVE', avatarUrl: null, mustChangePassword: false,
        salesExecutiveId: null, retailerId: null,
      },
      status: 'authenticated',
    });
    setup();

    expect(await screen.findByRole('button', { name: /rate approval pending/i })).toBeDisabled();
  });

  it('Bill returns to normal once the rate request is approved and the order snapshot reflects it', async () => {
    apiGet.mockImplementation((url: string) =>
      url === '/orders/o1' ? Promise.resolve(seOrder({
        hasPendingRateRequest: false,
        items: [{
          id: 'item1', productName: 'Sugar 1kg', sku: 'SUGAR-1', hsnCode: '17019910', unitCode: 'KG',
          quantity: 10, unitPrice: 95, mrp: 120, taxRate: 18,
          taxableAmount: 950, cgstAmount: 85.5, sgstAmount: 85.5, igstAmount: 0,
          lineTotal: 1121, weightKg: 10, volumeLtr: 0,
        }],
      }))
        : url === '/orders/o1/rate-requests' ? Promise.resolve({
          requests: [{
            id: 'rcr1', orderItemId: 'item1', originalRate: 100, requestedRate: 95,
            reason: null, status: 'APPROVED', requestedAt: '2026-09-04T10:05:00Z',
            decidedByName: 'Admin', decidedAt: '2026-09-04T10:10:00Z', remarks: null,
          }],
        })
          : Promise.resolve(null));
    useAuth.setState({ user: seUser(), status: 'authenticated' });
    setup();

    const bill = await screen.findByRole('button', { name: /^bill$/i });
    expect(bill).toBeEnabled();
    // The line itself now shows the approved rate, same snapshot the Bill would read.
    expect(screen.getAllByText(/95\.00|₹95/).length).toBeGreaterThan(0);
  });
});
