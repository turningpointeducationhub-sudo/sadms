import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, render, screen } from '@testing-library/react';
import * as React from 'react';
import { MemoryRouter } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi } from 'vitest';

/**
 * Admin → Orders: quick payment visibility (Payment / Collection Summary,
 * Part A).
 *
 * GET /orders already returns paidAmount/paymentStatus/balance on every row
 * (Payment V1 Phase 7) — this only pins that OrdersPage.tsx actually renders
 * them, and does so from the single existing /orders response rather than
 * an added per-row request.
 */

const apiGet = vi.fn();
const apiList = vi.fn();

vi.mock('@/lib/api', async () => {
  const actual = await vi.importActual<typeof import('@/lib/api')>('@/lib/api');

  return {
    ...actual,
    apiGet: (...args: unknown[]) => apiGet(...args),
    apiList: (...args: unknown[]) => apiList(...args),
  };
});

const { OrdersPage } = await import('@/pages/OrdersPage');
const { useAuth } = await import('@/store/auth');

function adminUser() {
  return {
    id: 'u1', tenantId: 't1', name: 'Admin', email: 'admin@sfa.test', phone: null,
    role: 'SUPER_ADMIN' as const, status: 'ACTIVE' as const, avatarUrl: null,
    mustChangePassword: false, salesExecutiveId: null, retailerId: null,
  };
}

function orderRow(overrides: Record<string, unknown> = {}) {
  return {
    id: 'ord-1', orderNumber: 'SO/2026-27/00001', status: 'PARTIAL' === 'PARTIAL' ? 'APPROVED' : 'APPROVED',
    source: 'ADMIN', orderDate: '2026-09-01T10:00:00.000Z',
    totalAmount: 2490.4, totalWeightKg: 10, totalVolumeLtr: 0, itemCount: 2,
    paymentStatus: 'PARTIAL', paidAmount: 1000, balance: 1490.4,
    retailer: { id: 'r1', code: 'RTL001', shopName: 'Test Shop' },
    salesExecutive: null, invoice: null, hasPendingRateRequest: false,
    ...overrides,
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

describe('OrdersPage — payment columns', () => {
  beforeEach(() => {
    apiGet.mockReset();
    apiList.mockReset();
    apiGet.mockResolvedValue([]);
    act(() => { useAuth.setState({ user: adminUser(), status: 'authenticated' }); });
  });

  it('1. Received column renders the row\'s paidAmount', async () => {
    apiList.mockResolvedValue({
      data: [orderRow()],
      meta: { page: 1, perPage: 25, total: 1, totalPages: 1, hasNext: false, hasPrevious: false },
    });
    setup();

    expect(await screen.findByText('₹1,000.00')).toBeInTheDocument();
  });

  it('2. Balance column renders the row\'s balance', async () => {
    apiList.mockResolvedValue({
      data: [orderRow()],
      meta: { page: 1, perPage: 25, total: 1, totalPages: 1, hasNext: false, hasPrevious: false },
    });
    setup();

    expect(await screen.findByText('₹1,490.40')).toBeInTheDocument();
  });

  it('3. Payment Status renders as a badge for each of UNPAID/PARTIAL/PAID', async () => {
    apiList.mockResolvedValue({
      data: [
        orderRow({ id: 'o1', orderNumber: 'SO/1', paymentStatus: 'UNPAID', paidAmount: 0, balance: 2490.4 }),
        orderRow({ id: 'o2', orderNumber: 'SO/2', paymentStatus: 'PARTIAL', paidAmount: 1000, balance: 1490.4 }),
        orderRow({ id: 'o3', orderNumber: 'SO/3', paymentStatus: 'PAID', paidAmount: 2490.4, balance: 0 }),
      ],
      meta: { page: 1, perPage: 25, total: 3, totalPages: 1, hasNext: false, hasPrevious: false },
    });
    setup();

    expect(await screen.findByText('UNPAID')).toBeInTheDocument();
    expect(screen.getByText('PARTIAL')).toBeInTheDocument();
    expect(screen.getByText('PAID')).toBeInTheDocument();
  });

  it('4. no extra per-row payment API call — only the one /orders request', async () => {
    apiList.mockResolvedValue({
      data: [orderRow(), orderRow({ id: 'ord-2', orderNumber: 'SO/2026-27/00002' })],
      meta: { page: 1, perPage: 25, total: 2, totalPages: 1, hasNext: false, hasPrevious: false },
    });
    setup();

    await screen.findByText('SO/2026-27/00001');
    // Exactly one call to /orders regardless of row count — payment data
    // rides along in that same response (paidAmount/paymentStatus/balance),
    // never a second request per row or per page.
    const orderCalls = apiList.mock.calls.filter((call) => call[0] === '/orders');
    expect(orderCalls).toHaveLength(1);
  });
});
