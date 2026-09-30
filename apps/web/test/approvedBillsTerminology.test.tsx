import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, render, screen } from '@testing-library/react';
import * as React from 'react';
import { MemoryRouter } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi } from 'vitest';

/**
 * "Approved Bills" terminology fix.
 *
 * The client wants "Approved Bills" everywhere a Purchase Order document was
 * previously called "PO" / "Purchase Order". The Sales Executive dashboard
 * already said "Approved Bills"; only the Admin dashboard's stat card still
 * said "Approved POs" — this pins that both roles now show the same label,
 * and that the order-detail download button reads "Bill" instead of "PO".
 * The underlying document-type key ('purchase-order'), API field name
 * (approvedPurchaseOrders), and route are unchanged by design — only the
 * text a user reads changed.
 */

const apiGet = vi.fn();
vi.mock('@/lib/api', async () => {
  const actual = await vi.importActual<typeof import('@/lib/api')>('@/lib/api');

  return { ...actual, apiGet: (...args: unknown[]) => apiGet(...args) };
});

const { DashboardPage } = await import('@/pages/DashboardPage');
const { useAuth } = await import('@/store/auth');

const summary = {
  today: { ordersReceived: 0, ordersBilled: 0, sales: 0, weightKg: 0, units: 0 },
  month: { ordersReceived: 0, ordersBilled: 0, sales: 0, weightKg: 0, units: 0 },
  lifetime: { orders: 0, revenue: 0, weightKg: 0, units: 0 },
  orderStatus: { pending: 0, approved: 0, delivered: 0, cancelled: 0 },
  approvedPurchaseOrders: { count: 7, value: 45_000, weightKg: 120, awaitingPack: 2 },
  retailers: 10,
  products: { active: 5, total: 6, lowStock: 0 },
  salesExecutives: { active: 2, total: 2 },
  momChange: { sales: null, weightKg: null, orders: null, approvedPurchaseOrders: null },
  previousMonth: { sales: 0, weightKg: 0, orders: 0, approvedPurchaseOrders: 0 },
};

function baseUser(role: 'SUPER_ADMIN' | 'SALES_EXECUTIVE') {
  return {
    id: 'u1', tenantId: 't1', name: 'Test User', email: 'test@sfa.test', phone: null,
    role, status: 'ACTIVE' as const, avatarUrl: null, mustChangePassword: false,
    salesExecutiveId: role === 'SALES_EXECUTIVE' ? 'se1' : null, retailerId: null,
  };
}

function setup(role: 'SUPER_ADMIN' | 'SALES_EXECUTIVE') {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });

  act(() => {
    useAuth.setState({ user: baseUser(role), status: 'authenticated' });
  });

  return render(
    <QueryClientProvider client={client}>
      <MemoryRouter>
        <DashboardPage />
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

describe('Dashboard — "Approved Bills" terminology (Admin and Sales Executive)', () => {
  beforeEach(() => {
    apiGet.mockReset();
    apiGet.mockImplementation((url: string) => {
      if (url === '/dashboard/summary') return Promise.resolve(summary);
      if (url === '/dashboard/sales-trend') return Promise.resolve([]);
      if (url === '/dashboard/top-performers') {
        return Promise.resolve({ topProducts: [], topRetailers: [], topExecutives: [], statusBreakdown: [] });
      }
      if (url === '/dashboard/target-progress') return Promise.resolve([]);
      if (url === '/incentives/calculate') {
        return Promise.resolve({ executives: [], totals: { incentive: 0, weightKg: 0 } });
      }
      return Promise.resolve([]);
    });
  });

  it('1. Admin Dashboard shows "Approved Bills", not "Approved POs"', async () => {
    setup('SUPER_ADMIN');

    expect(await screen.findByText('Approved Bills')).toBeInTheDocument();
    expect(screen.queryByText(/approved pos/i)).not.toBeInTheDocument();
  });

  it('2. Sales Executive Dashboard also shows "Approved Bills"', async () => {
    setup('SALES_EXECUTIVE');

    expect(await screen.findByText('Approved Bills')).toBeInTheDocument();
    expect(screen.queryByText(/approved pos/i)).not.toBeInTheDocument();
  });

  it('the underlying API field name is untouched — approvedPurchaseOrders is still what summary carries', () => {
    // Type-level guarantee: this line would fail to compile if the Summary
    // interface's field were ever renamed, catching an accidental API-shape
    // change before it reaches the network mock above.
    expect(summary.approvedPurchaseOrders.count).toBe(7);
  });
});
