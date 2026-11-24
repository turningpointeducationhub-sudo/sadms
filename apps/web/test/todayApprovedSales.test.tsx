import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, render, screen, waitFor } from '@testing-library/react';
import * as React from 'react';
import { MemoryRouter } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi } from 'vitest';

/**
 * P24 — Sales Executive dashboard "Today's Approved Sales".
 *
 * The executive's lead card used to read "Today's sales … N orders received · N billed", where "billed" counted
 * orders that were merely approved (the tax invoice is raised only at dispatch). It now shows the backend's
 * todayApproved figure — orders the executive placed today and the office approved — with a one-line explanation
 * that wraps on a phone. The admin card keeps its figures; only "billed" becomes "approved". A new ORDER_*
 * notification arriving through the bell's existing poll refreshes the dashboard, so approval shows up without
 * signing out.
 */

const apiGet = vi.fn();
vi.mock('@/lib/api', async () => {
  const actual = await vi.importActual<typeof import('@/lib/api')>('@/lib/api');

  return { ...actual, apiGet: (...args: unknown[]) => apiGet(...args) };
});

const { DashboardPage } = await import('@/pages/DashboardPage');
const { NotificationBell } = await import('@/components/layout/NotificationBell');
const { StatCard } = await import('@/components/ui');
const { useAuth } = await import('@/store/auth');

function summary(todayApproved: { orders: number; value: number } | null) {
  return {
    today: { ordersReceived: 10, ordersBilled: 6, sales: 1999.98, weightKg: 12.5, units: 30 },
    todayApproved,
    month: { ordersReceived: 0, ordersBilled: 3, sales: 0, weightKg: 0, units: 0 },
    lifetime: { orders: 0, revenue: 0, weightKg: 0, units: 0 },
    orderStatus: { pending: 0, approved: 0, delivered: 0, cancelled: 0 },
    approvedPurchaseOrders: { count: 0, value: 0, weightKg: 0, awaitingPack: 0 },
    retailers: 2,
    products: { active: 5, total: 6, lowStock: 0 },
    salesExecutives: { active: 2, total: 2 },
    momChange: { sales: null, weightKg: null, orders: null, approvedPurchaseOrders: null },
    previousMonth: { sales: 0, weightKg: 0, orders: 0, approvedPurchaseOrders: 0 },
  };
}

function mockDashboard(data: ReturnType<typeof summary>) {
  apiGet.mockImplementation((url: string) => {
    if (url === '/dashboard/summary') return Promise.resolve(data);
    if (url === '/dashboard/sales-trend') return Promise.resolve([]);
    if (url === '/dashboard/top-performers') {
      return Promise.resolve({ topProducts: [], topRetailers: [], topExecutives: [], statusBreakdown: [] });
    }
    if (url === '/incentives/calculate') return Promise.resolve({ executives: [], totals: { incentive: 0, weightKg: 0 } });
    return Promise.resolve([]);
  });
}

function renderDashboard(role: 'SUPER_ADMIN' | 'SALES_EXECUTIVE') {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  act(() => {
    useAuth.setState({
      user: {
        id: 'u1', tenantId: 't1', name: 'Test User', email: 'test@sfa.test', phone: null,
        role, status: 'ACTIVE' as const, avatarUrl: null, mustChangePassword: false,
        salesExecutiveId: role === 'SALES_EXECUTIVE' ? 'se1' : null, retailerId: null,
      },
      status: 'authenticated',
    });
  });

  return render(
    <QueryClientProvider client={client}>
      <MemoryRouter>
        <DashboardPage />
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

describe("Sales Executive dashboard — Today's Approved Sales", () => {
  beforeEach(() => apiGet.mockReset());

  it('1. shows the approved count and value from todayApproved, with the explanation, and never "billed"', async () => {
    mockDashboard(summary({ orders: 4, value: 1099.98 }));
    renderDashboard('SALES_EXECUTIVE');

    expect(await screen.findByText("Today's Approved Sales")).toBeInTheDocument();
    const hint = await screen.findByText('4 orders · Orders placed today and approved by Admin.');
    expect(hint.className).toContain('whitespace-normal');
    expect(hint.className).not.toContain('truncate');
    expect(screen.getAllByText(/1,099\.98/).length).toBeGreaterThan(0);
    // The old figures (10 received / 6 billed / 1,999.98) are not what the executive's card shows.
    expect(screen.queryByText(/billed/i)).not.toBeInTheDocument();
    expect(screen.queryByText("Today's sales")).not.toBeInTheDocument();
    expect(screen.queryByText(/1,999\.98/)).not.toBeInTheDocument();
  });

  it('2. one approved order reads "1 order"', async () => {
    mockDashboard(summary({ orders: 1, value: 200 }));
    renderDashboard('SALES_EXECUTIVE');

    expect(await screen.findByText('1 order · Orders placed today and approved by Admin.')).toBeInTheDocument();
  });

  it('3. nothing approved yet reads 0 orders, ₹0', async () => {
    mockDashboard(summary({ orders: 0, value: 0 }));
    renderDashboard('SALES_EXECUTIVE');

    expect(await screen.findByText('0 orders · Orders placed today and approved by Admin.')).toBeInTheDocument();
  });

  it('4. admin keeps "Today\'s sales" and its figures; "billed" becomes "approved"; no executive card', async () => {
    mockDashboard(summary(null));
    renderDashboard('SUPER_ADMIN');

    expect(await screen.findByText("Today's sales")).toBeInTheDocument();
    // Wraps rather than clipping: "approved" is longer than the old "billed" and was cut at 1366 px.
    expect((await screen.findByText('12.5 KG · 10 received · 6 approved')).className).toContain('whitespace-normal');
    expect(screen.queryByText("Today's Approved Sales")).not.toBeInTheDocument();
    expect(screen.queryByText(/billed/i)).not.toBeInTheDocument();
  });
});

describe('StatCard — wrapHint opt-in', () => {
  it('5. default hint still truncates; wrapHint wraps it', () => {
    const { unmount } = render(<StatCard label="A" value="1" hint="default hint" />);
    expect(screen.getByText('default hint').className).toContain('truncate');
    unmount();

    render(<StatCard label="A" value="1" hint="wrapped hint" wrapHint />);
    const hint = screen.getByText('wrapped hint');
    expect(hint.className).toContain('whitespace-normal');
    expect(hint.className).toContain('break-words');
    expect(hint.className).not.toContain('truncate');
  });
});

describe('NotificationBell — a new order notification refreshes the dashboard', () => {
  beforeEach(() => apiGet.mockReset());

  function item(id: string, type: string) {
    return { id, type, title: id, message: '', link_url: null, read_at: null, created_at: '2026-10-11 08:00:00' };
  }

  async function setupBell(responses: Array<{ items: ReturnType<typeof item>[]; unreadCount: number }>) {
    let call = 0;
    apiGet.mockImplementation((url: string) => {
      if (url === '/notifications') return Promise.resolve(responses[Math.min(call++, responses.length - 1)]);
      return Promise.resolve([]);
    });
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    const invalidate = vi.spyOn(client, 'invalidateQueries');
    render(
      <QueryClientProvider client={client}>
        <NotificationBell />
      </QueryClientProvider>,
    );
    await waitFor(() => expect(call).toBe(1));
    // Let the first response render (the bell's label carries its unread count) before polling again.
    const firstUnread = responses[0].unreadCount;
    await screen.findByLabelText(firstUnread > 0 ? `Notifications, ${firstUnread} unread` : 'Notifications');
    const poll = async () => {
      const before = call;
      await act(async () => {
        await client.refetchQueries({ queryKey: ['notifications'] });
      });
      await waitFor(() => expect(call).toBe(before + 1));
    };
    const dashboardInvalidations = () =>
      invalidate.mock.calls.filter(([f]) => JSON.stringify(f?.queryKey) === '["dashboard"]').length;
    const ordersInvalidations = () =>
      invalidate.mock.calls.filter(([f]) => JSON.stringify(f?.queryKey) === '["orders"]').length;

    return { poll, dashboardInvalidations, ordersInvalidations };
  }

  it('6. first load is only the baseline — existing notifications do not trigger a refresh', async () => {
    const bell = await setupBell([{ items: [item('n1', 'ORDER_APPROVED')], unreadCount: 1 }]);
    await act(async () => {});
    expect(bell.dashboardInvalidations()).toBe(0);
  });

  it('7. a new ORDER_APPROVED notification on the next poll refreshes dashboard and orders once', async () => {
    const bell = await setupBell([
      { items: [item('n1', 'ORDER_APPROVED')], unreadCount: 1 },
      { items: [item('n2', 'ORDER_APPROVED'), item('n1', 'ORDER_APPROVED')], unreadCount: 2 },
    ]);
    await bell.poll();
    await waitFor(() => expect(bell.dashboardInvalidations()).toBe(1));
    expect(bell.ordersInvalidations()).toBe(1);

    // The same list again (nothing new) must not refresh again.
    await bell.poll();
    expect(bell.dashboardInvalidations()).toBe(1);
  });

  it('8. a new non-order notification does not refresh the dashboard', async () => {
    const bell = await setupBell([
      { items: [], unreadCount: 0 },
      { items: [item('n3', 'GENERAL')], unreadCount: 1 },
    ]);
    await bell.poll();
    await act(async () => {});
    expect(bell.dashboardInvalidations()).toBe(0);
  });
});
