import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import * as React from 'react';
import { MemoryRouter } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi } from 'vitest';

/**
 * Admin Orders → Rate Requests tab (Rule 3 of the rate-approval workflow:
 * lives inside Orders, not a new nav module).
 */

const apiGet = vi.fn();
const apiList = vi.fn();
const apiPatch = vi.fn();

vi.mock('@/lib/api', async () => {
  const actual = await vi.importActual<typeof import('@/lib/api')>('@/lib/api');

  return {
    ...actual,
    apiGet: (...args: unknown[]) => apiGet(...args),
    apiList: (...args: unknown[]) => apiList(...args),
    apiPatch: (...args: unknown[]) => apiPatch(...args),
  };
});

const { OrdersPage } = await import('@/pages/OrdersPage');
const { useAuth } = await import('@/store/auth');

const emptyOrdersPage = { data: [], meta: { page: 1, perPage: 25, total: 0, totalPages: 0, hasNext: false, hasPrevious: false } };

function pendingRequestsPage(count: number) {
  return {
    data: [{
      id: 'rcr1', orderId: 'o1', orderItemId: 'item1', originalRate: 100, requestedRate: 95,
      reason: 'Bulk order', status: 'PENDING', requestedAt: '2026-09-04T10:00:00Z',
      decidedByName: null, decidedAt: null, remarks: null,
      orderNumber: 'SO/2026-27/00001', orderStatus: 'PENDING', retailerName: 'Test Shop',
      executiveName: 'Amar Patil', productName: 'Sugar 1kg', sku: 'SUGAR-1',
    }],
    meta: { page: 1, perPage: 100, total: count, totalPages: 1, hasNext: false, hasPrevious: false },
  };
}

function adminUser() {
  return {
    id: 'a1', tenantId: 't1', name: 'Admin', email: 'admin@sfa.test', phone: null,
    role: 'SUPER_ADMIN' as const, status: 'ACTIVE' as const, avatarUrl: null,
    mustChangePassword: false, salesExecutiveId: null, retailerId: null,
  };
}

function setup() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });

  return render(
    <QueryClientProvider client={client}>
      <MemoryRouter initialEntries={['/orders']}>
        <OrdersPage />
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

describe('OrdersPage — Rate Requests tab', () => {
  beforeEach(() => {
    apiGet.mockReset();
    apiList.mockReset();
    apiPatch.mockReset();
    apiGet.mockResolvedValue([]); // /sales-executives/options
    apiList.mockImplementation((url: string, params?: Record<string, unknown>) => {
      if (url === '/orders') return Promise.resolve(emptyOrdersPage);
      if (url === '/rate-requests') return Promise.resolve(pendingRequestsPage(1));
      return Promise.resolve(emptyOrdersPage);
    });
    useAuth.setState({ user: adminUser(), status: 'authenticated' });
  });

  it('the tab bar is visible for Admin with a pending-count badge', async () => {
    setup();

    expect(await screen.findByRole('button', { name: /rate requests/i })).toBeInTheDocument();
    expect(await screen.findByText('1')).toBeInTheDocument();
  });

  it('switching to the tab shows the queue with the pending request', async () => {
    setup();

    await userEvent.click(await screen.findByRole('button', { name: /rate requests/i }));

    expect(await screen.findByText('SO/2026-27/00001')).toBeInTheDocument();
    expect(screen.getByText('Sugar 1kg')).toBeInTheDocument();
    expect(screen.getByText('Test Shop')).toBeInTheDocument();
    expect(screen.getByText('Amar Patil')).toBeInTheDocument();
  });

  it('approving calls PATCH /rate-requests/{id}/approve', async () => {
    apiPatch.mockResolvedValue({ request: { id: 'rcr1', status: 'APPROVED' } });
    setup();

    await userEvent.click(await screen.findByRole('button', { name: /rate requests/i }));
    await userEvent.click(await screen.findByRole('button', { name: /^approve$/i }));
    await userEvent.click(screen.getByRole('button', { name: /^approve$/i })); // confirm in dialog

    await waitFor(() => expect(apiPatch).toHaveBeenCalledWith('/rate-requests/rcr1/approve', {}));
  });

  it('rejecting calls PATCH /rate-requests/{id}/reject with remarks', async () => {
    apiPatch.mockResolvedValue({ request: { id: 'rcr1', status: 'REJECTED' } });
    setup();

    await userEvent.click(await screen.findByRole('button', { name: /rate requests/i }));
    await userEvent.click(await screen.findByRole('button', { name: /^reject$/i }));
    await userEvent.type(screen.getByLabelText(/remarks/i), 'Too steep a discount');
    await userEvent.click(screen.getByRole('button', { name: /^reject$/i }));

    await waitFor(() => expect(apiPatch).toHaveBeenCalledWith('/rate-requests/rcr1/reject', { remarks: 'Too steep a discount' }));
  });

  it('the Orders list shows a pending-rate indicator on the affected order — sourced from the row itself, not a capped cross-reference', async () => {
    apiList.mockImplementation((url: string) => {
      if (url === '/orders') {
        return Promise.resolve({
          data: [{
            id: 'o1', orderNumber: 'SO/2026-27/00001', status: 'PENDING', source: 'SALES_EXECUTIVE',
            orderDate: '2026-09-04T10:00:00Z', totalAmount: 1180, totalWeightKg: 10, totalVolumeLtr: 0,
            itemCount: 1, paymentStatus: 'UNPAID',
            retailer: { id: 'r1', code: 'R001', shopName: 'Test Shop' },
            salesExecutive: { id: 'se1', employeeCode: 'EMP001', user: { name: 'Amar Patil' } },
            invoice: null,
            hasPendingRateRequest: true,
          }],
          meta: { page: 1, perPage: 25, total: 1, totalPages: 1, hasNext: false, hasPrevious: false },
        });
      }
      if (url === '/rate-requests') return Promise.resolve(pendingRequestsPage(1));
      return Promise.resolve(emptyOrdersPage);
    });
    setup();

    expect(await screen.findByText(/rate approval pending/i)).toBeInTheDocument();
  });

  it('regression: an order past the old 100-row cap still shows the indicator correctly (no cross-reference to truncate)', async () => {
    // The /rate-requests response here deliberately does NOT mention this
    // order at all -- if the indicator were still derived by cross-referencing
    // a capped /rate-requests list (the pre-review implementation), this
    // order would wrongly show no indicator. It reads hasPendingRateRequest
    // straight off its own /orders row instead, so it cannot be starved by
    // what any other query returned.
    apiList.mockImplementation((url: string) => {
      if (url === '/orders') {
        return Promise.resolve({
          data: [{
            id: 'o101', orderNumber: 'SO/2026-27/00101', status: 'PENDING', source: 'SALES_EXECUTIVE',
            orderDate: '2026-09-04T10:00:00Z', totalAmount: 500, totalWeightKg: 2, totalVolumeLtr: 0,
            itemCount: 1, paymentStatus: 'UNPAID',
            retailer: { id: 'r101', code: 'R101', shopName: 'The 101st Shop' },
            salesExecutive: { id: 'se1', employeeCode: 'EMP001', user: { name: 'Amar Patil' } },
            invoice: null,
            hasPendingRateRequest: true,
          }],
          meta: { page: 1, perPage: 25, total: 1, totalPages: 1, hasNext: false, hasPrevious: false },
        });
      }
      // Simulates 100 other, unrelated pending requests already filling the
      // capped admin-queue response -- this order's request is not among them.
      if (url === '/rate-requests') return Promise.resolve(emptyOrdersPage);
      return Promise.resolve(emptyOrdersPage);
    });
    setup();

    expect(await screen.findByText('The 101st Shop')).toBeInTheDocument();
    expect(await screen.findByText(/rate approval pending/i)).toBeInTheDocument();
  });
});
