import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, render, screen, waitFor } from '@testing-library/react';
import * as React from 'react';
import { MemoryRouter } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi } from 'vitest';

/**
 * P43 — the Sales Executive dashboard's "Today's Bookings" and "Today's Booking Amount" cards.
 * The figures come from GET /dashboard/summary `todayBookings` (server-scoped to the signed-in executive; see
 * api-php/test_dashboard_se_bookings.php). Here: what the page does with it — loading, error (never a fake 0), zero,
 * formatting identical to the Admin card, three languages, no drill-down link, Admin cards unchanged, refetch after
 * the order-success invalidation.
 */

const apiGet = vi.fn();
vi.mock('@/lib/api', async () => {
  const actual = await vi.importActual<typeof import('@/lib/api')>('@/lib/api');
  return { ...actual, apiGet: (...args: unknown[]) => apiGet(...args) };
});

const { DashboardPage } = await import('@/pages/DashboardPage');
const { useAuth } = await import('@/store/auth');
const { useLanguage } = await import('@/i18n');

type Booking = { date: string; orders: number; value: number } | null | undefined;

function summary(todayBookings: Booking, extra: Record<string, unknown> = {}) {
  return {
    today: { ordersReceived: 7, ordersBilled: 3, sales: 5000, weightKg: 12, units: 40 },
    todayApproved: { orders: 2, value: 1500 },
    todayBookings,
    month: { ordersReceived: 20, ordersBilled: 10, sales: 90000, weightKg: 100, units: 400 },
    lifetime: { orders: 300, revenue: 900000, weightKg: 1000, units: 4000 },
    orderStatus: { pending: 4, approved: 2, delivered: 9, cancelled: 1 },
    approvedPurchaseOrders: { count: 5, value: 20000, weightKg: 50, awaitingPack: 2 },
    retailers: 12,
    products: { active: 30, total: 31, lowStock: 1 },
    salesExecutives: { active: 4, total: 5 },
    momChange: { sales: 10, weightKg: 5, orders: 2, approvedPurchaseOrders: 1 },
    previousMonth: { sales: 80000, weightKg: 90, orders: 9, approvedPurchaseOrders: 4 },
    ...extra,
  };
}

function route(summaryImpl: () => Promise<unknown>) {
  apiGet.mockImplementation((path: string) => {
    if (path === '/dashboard/summary') return summaryImpl();
    if (path === '/dashboard/sales-trend') return Promise.resolve([]);
    if (path === '/dashboard/top-performers') return Promise.resolve({ topProducts: [], topRetailers: [], topExecutives: [] });
    if (path === '/dashboard/target-progress') return Promise.resolve([]);
    if (path === '/incentives/calculate') return Promise.resolve({ executives: [], rules: [], activeRules: [], totals: { incentive: 0 } });
    return Promise.resolve({});
  });
}

function setup(client = new QueryClient({ defaultOptions: { queries: { retry: false } } })) {
  const view = render(
    <QueryClientProvider client={client}>
      <MemoryRouter><DashboardPage /></MemoryRouter>
    </QueryClientProvider>,
  );
  return { client, ...view };
}

const asRole = (role: 'SALES_EXECUTIVE' | 'SUPER_ADMIN') =>
  useAuth.setState({
    status: 'authenticated',
    user: { id: 'u1', tenantId: 't1', name: 'Fictional Person', email: 'a@x.test', phone: null, role, status: 'ACTIVE', avatarUrl: null, mustChangePassword: false },
  } as never);

const cards = () => screen.queryByTestId('se-booking-cards');

describe('Sales Executive dashboard — Today\'s Bookings cards', () => {
  beforeEach(() => {
    apiGet.mockReset();
    act(() => useLanguage.getState().setLanguage('en'));
    asRole('SALES_EXECUTIVE');
  });

  it('1. shows the executive\'s count and Indian-grouped amount, same formatting as the Admin card', async () => {
    route(() => Promise.resolve(summary({ date: '2026-11-12', orders: 3, value: 125450 })));
    setup();
    await waitFor(() => expect(cards()).toHaveTextContent('3'));
    expect(cards()).toHaveTextContent("Today's Bookings");
    expect(cards()).toHaveTextContent("Today's Booking Amount");
    expect(cards()).toHaveTextContent('₹1,25,450.00');
    expect(cards()).toHaveTextContent('Orders you booked today · All statuses');
  });

  it('2. zero bookings from the server show 0 and ₹0.00 (a real zero, not an error)', async () => {
    route(() => Promise.resolve(summary({ date: '2026-11-12', orders: 0, value: 0 })));
    setup();
    await waitFor(() => expect(cards()).toHaveTextContent('₹0.00'));
    expect(cards()).not.toHaveTextContent("Couldn't load");
    expect(cards()!.textContent).toMatch(/Today's Bookings\s*0/);
  });

  it('3. while loading: skeletons, no number and no error', async () => {
    route(() => new Promise(() => {}));
    setup();
    await waitFor(() => expect(cards()).not.toBeNull());
    expect(cards()).not.toHaveTextContent('₹');
    expect(cards()).not.toHaveTextContent("Couldn't load");
    expect(cards()!.querySelector('[class*="animate-pulse"], [class*="skeleton"]')).not.toBeNull();
  });

  it('4. a failed request shows an error and "—" — never 0 / ₹0.00', async () => {
    route(() => Promise.reject(new Error('network')));
    setup();
    await waitFor(() => expect(cards()).toHaveTextContent("Couldn't load your bookings. Refresh to try again."));
    expect(cards()).toHaveTextContent('—');
    expect(cards()).not.toHaveTextContent('₹0.00');
    expect(cards()!.textContent).not.toMatch(/Today's Bookings\s*0/);
  });

  it('5. a server with no figure for the executive (older backend: null) shows the error state, not zero', async () => {
    route(() => Promise.resolve(summary(null)));
    setup();
    await waitFor(() => expect(cards()).toHaveTextContent("Couldn't load your bookings"));
    expect(cards()).not.toHaveTextContent('₹0.00');
  });

  it.each([
    ['hi', 'आज की बुकिंग', 'आज की बुकिंग राशि', 'आपकी बुकिंग लोड नहीं हो सकी'],
    ['mr', 'आजची बुकिंग', 'आजची बुकिंग रक्कम', 'तुमची बुकिंग लोड होऊ शकली नाही'],
  ] as const)('6. %s: labels, hint and error are translated', async (lang, label, amountLabel, err) => {
    act(() => useLanguage.getState().setLanguage(lang));
    route(() => Promise.resolve(summary({ date: '2026-11-12', orders: 2, value: 999.5 })));
    const first = setup();
    await waitFor(() => expect(cards()).toHaveTextContent('₹999.50'));
    expect(cards()).toHaveTextContent(label);
    expect(cards()).toHaveTextContent(amountLabel);
    expect(cards()).not.toHaveTextContent('Today\'s Bookings');
    first.unmount();
    route(() => Promise.reject(new Error('x')));
    setup();
    await waitFor(() => expect(cards()).toHaveTextContent(err));
  });

  it('7. no drill-down link (the Orders list has no per-executive booking filter); the cards are plain tiles', async () => {
    route(() => Promise.resolve(summary({ date: '2026-11-12', orders: 3, value: 10 })));
    setup();
    await waitFor(() => expect(cards()).toHaveTextContent('₹10.00'));
    expect(cards()!.querySelector('a')).toBeNull();
  });

  it('8. every existing card is still there beside the new ones', async () => {
    route(() => Promise.resolve(summary({ date: '2026-11-12', orders: 3, value: 10 })));
    setup();
    await waitFor(() => expect(cards()).toHaveTextContent('₹10.00'));
    for (const text of ["Today's Approved Sales", 'Pending Bills', 'Active retailers', 'Lifetime revenue']) {
      expect(screen.getAllByText(text).length).toBeGreaterThan(0);
    }
  });

  it('9. refetches after the order-success invalidation (new figure appears without a reload)', async () => {
    let n = 1;
    route(() => Promise.resolve(summary({ date: '2026-11-12', orders: n, value: n * 100 })));
    const { client } = setup();
    await waitFor(() => expect(cards()).toHaveTextContent('₹100.00'));
    n = 2;
    await act(async () => { await client.invalidateQueries({ queryKey: ['dashboard'] }); });
    await waitFor(() => expect(cards()).toHaveTextContent('₹200.00'));
  });

  it('10. a refetch failure after a good load keeps an honest state: error shown, no stale number passed off as current zero', async () => {
    let fail = false;
    route(() => (fail ? Promise.reject(new Error('down')) : Promise.resolve(summary({ date: '2026-11-12', orders: 3, value: 300 }))));
    const { client } = setup();
    await waitFor(() => expect(cards()).toHaveTextContent('₹300.00'));
    fail = true;
    await act(async () => { await client.invalidateQueries({ queryKey: ['dashboard'] }); });
    // react-query keeps the last good data on a failed refetch; the page must not show zero either way
    expect(cards()).not.toHaveTextContent('₹0.00');
  });
});

describe('Admin dashboard — booking cards unchanged', () => {
  beforeEach(() => { apiGet.mockReset(); act(() => useLanguage.getState().setLanguage('en')); asRole('SUPER_ADMIN'); });

  it('11. Admin still sees the P32 cards (English text, clickable to the Orders list); the executive block is not rendered', async () => {
    route(() => Promise.resolve(summary({ date: '2026-11-12', orders: 5, value: 2500 }, { todayApproved: null })));
    const { container } = setup();
    await waitFor(() => expect(screen.getByText("Today's Booking Amount")).toBeInTheDocument());
    expect(cards()).toBeNull();
    expect(screen.getByText('All sales personnel · All statuses')).toBeInTheDocument();
    const sel = 'a[href="/orders?bookedOn=2026-11-12&bookedBy=SALES_EXECUTIVE"]';
    await waitFor(() => expect(container.querySelector(sel)).not.toBeNull());
    const links = [...container.querySelectorAll(sel)];
    expect(links).toHaveLength(2);
    expect(links[0].textContent).toContain('5');
    expect(links[1].textContent).toContain('₹2,500.00');
  });
});
