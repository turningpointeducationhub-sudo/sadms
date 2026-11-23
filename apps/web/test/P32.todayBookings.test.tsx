import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter, Route, Routes, useLocation } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi } from 'vitest';

/**
 * P32 — Admin dashboard "Today's Bookings" / "Today's Booking Amount" (salesperson bookings) and their drill-down
 * (Orders ?bookedOn=&bookedBy=SALES_EXECUTIVE).
 *
 * The figures are computed server-side (DashboardController::summary todayBookings; OrderController::index meta.total
 * / meta.totalAmount — test_dashboard_today_bookings.php). This pins the screen: placement after the existing eight
 * cards, formatting, 0 / ₹0.00, a loading skeleton, an error instead of a misleading zero, the link, and the Orders
 * banner showing the server's full-set totals with no status or salesperson filter sent.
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

// Unrelated to P32 and has its own tests; stubbed so the dashboard renders without its incentive fixtures.
vi.mock('@/components/IncentiveStatusCard', () => ({ IncentiveStatusCard: () => null }));

const { DashboardPage } = await import('@/pages/DashboardPage');
const { OrdersPage } = await import('@/pages/OrdersPage');
const { useAuth } = await import('@/store/auth');

function user(role: 'SUPER_ADMIN' | 'SALES_EXECUTIVE') {
  return {
    id: 'u1', tenantId: 't1', name: 'Asha Admin', email: 'a@sfa.test', phone: null,
    role, status: 'ACTIVE' as const, avatarUrl: null,
    mustChangePassword: false, salesExecutiveId: role === 'SALES_EXECUTIVE' ? 'se1' : null, retailerId: null,
  };
}

function summary(todayBookings: { date: string; orders: number; value: number } | null) {
  return {
    today: { ordersReceived: 12, ordersBilled: 7, sales: 5000, weightKg: 20, units: 30 },
    todayApproved: null,
    todayBookings,
    month: { ordersReceived: 100, ordersBilled: 80, sales: 99999, weightKg: 500, units: 600 },
    lifetime: { orders: 1000, revenue: 1234567, weightKg: 9000, units: 10000 },
    orderStatus: { pending: 3, approved: 2, delivered: 50, cancelled: 4 },
    approvedPurchaseOrders: { count: 9, value: 4500, weightKg: 40, awaitingPack: 2 },
    retailers: 1280,
    products: { active: 40, total: 45, lowStock: 0 },
    salesExecutives: { active: 6, total: 7 },
    momChange: { sales: 10, weightKg: 5, orders: 2, approvedPurchaseOrders: 1 },
    previousMonth: { sales: 90000, weightKg: 450, orders: 70, approvedPurchaseOrders: 8 },
  };
}

function mockDashboard(summaryResult: () => Promise<unknown>) {
  apiGet.mockImplementation((url: string) => {
    if (url === '/dashboard/summary') return summaryResult();
    if (url === '/dashboard/top-performers') return Promise.resolve({ topProducts: [], topRetailers: [], topExecutives: [], statusBreakdown: [] });
    return Promise.resolve([]);
  });
}

function LocationProbe() {
  const location = useLocation();
  return <p data-testid="location">{location.pathname}{location.search}</p>;
}

function renderAt(path: string) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(
    <QueryClientProvider client={client}>
      <MemoryRouter initialEntries={[path]}>
        <Routes>
          <Route path="/" element={<DashboardPage />} />
          <Route path="/orders" element={<><OrdersPage /><LocationProbe /></>} />
        </Routes>
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

const EXISTING_EIGHT = [
  'Active sales persons', 'Total products', 'Monthly sale', 'Approved Bills',
  "Today's sales", 'Pending approval', 'Active retailers', 'Lifetime revenue',
];

describe('P32 — dashboard booking cards', () => {
  beforeEach(() => {
    apiGet.mockReset();
    apiList.mockReset();
    apiList.mockResolvedValue({ data: [], meta: { page: 1, perPage: 25, total: 0, totalPages: 0, totalAmount: 0 } });
    act(() => { useAuth.setState({ user: user('SUPER_ADMIN'), status: 'authenticated' }); });
  });

  it('1. admin: ten cards, the two new ones after the existing eight, Indian currency, the required subtitles', async () => {
    mockDashboard(() => Promise.resolve(summary({ date: '2026-10-24', orders: 37, value: 125450 })));
    renderAt('/');

    expect(await screen.findByText('37')).toBeInTheDocument();
    expect(screen.getByText('₹1,25,450.00')).toBeInTheDocument();
    expect(screen.getByText('All sales personnel · All statuses')).toBeInTheDocument();
    expect(screen.getByText('Total booking value · All statuses')).toBeInTheDocument();

    const labels = [...EXISTING_EIGHT, "Today's Bookings", "Today's Booking Amount"];
    const text = document.body.textContent ?? '';
    const positions = labels.map((label) => text.indexOf(label));
    positions.forEach((p, i) => expect(p, labels[i]).toBeGreaterThanOrEqual(0));
    expect([...positions].sort((a, b) => a - b)).toEqual(positions);
    // Before the charts.
    expect(text.indexOf("Today's Booking Amount")).toBeLessThan(text.indexOf('Sales trend') === -1 ? Infinity : text.indexOf('Sales trend'));
    // Existing "Today's sales" keeps its own rule and figures.
    expect(screen.getByText('20.0 KG · 12 received · 7 approved')).toBeInTheDocument();
  });

  it('2. both cards link to the Orders list on the server\'s booking date, which opens with all statuses and salespeople', async () => {
    mockDashboard(() => Promise.resolve(summary({ date: '2026-10-24', orders: 2, value: 300.5 })));
    renderAt('/');

    const links = await screen.findAllByRole('link', { name: /open orders booked today/i });
    expect(links).toHaveLength(2);
    links.forEach((link) => expect(link).toHaveAttribute('href', '/orders?bookedOn=2026-10-24&bookedBy=SALES_EXECUTIVE'));

    await userEvent.click(links[1]!);
    expect(await screen.findByTestId('location')).toHaveTextContent('/orders?bookedOn=2026-10-24&bookedBy=SALES_EXECUTIVE');
    await waitFor(() => expect(apiList).toHaveBeenCalled());
    const params = apiList.mock.calls.at(-1)?.[1] as Record<string, unknown>;
    expect(params).toMatchObject({ bookedOn: '2026-10-24', bookedBy: 'SALES_EXECUTIVE' });
    expect(params).not.toHaveProperty('status');
    expect(params).not.toHaveProperty('salesExecutiveId');
  });

  it('3. no bookings: 0 and ₹0.00', async () => {
    mockDashboard(() => Promise.resolve(summary({ date: '2026-10-24', orders: 0, value: 0 })));
    renderAt('/');

    const [card, amount] = await screen.findAllByRole('link', { name: /open orders booked today/i });
    expect(within(card!).getByText('0')).toBeInTheDocument();
    expect(within(amount!).getByText('₹0.00')).toBeInTheDocument();
  });

  it('4. API failure: an error on both cards, not a zero, and no link', async () => {
    mockDashboard(() => Promise.reject(new Error('Network Error')));
    renderAt('/');

    const errors = await screen.findAllByText("Couldn't load bookings. Refresh to try again.");
    expect(errors).toHaveLength(2);
    expect(screen.queryByRole('link', { name: /open orders booked today/i })).not.toBeInTheDocument();
    const card = screen.getByText("Today's Bookings").closest('div')!.parentElement!;
    expect(within(card).queryByText('0')).not.toBeInTheDocument();
  });

  it('5. while loading: skeletons, not zeros', async () => {
    mockDashboard(() => new Promise(() => {}));
    renderAt('/');

    const label = await screen.findByText("Today's Bookings");
    const card = label.closest('a') ?? label.parentElement!;
    expect(within(card).queryByText('0')).not.toBeInTheDocument();
    expect(screen.queryByText("Couldn't load bookings. Refresh to try again.")).not.toBeInTheDocument();
  });

  it('6. Sales Executive (P43): sees the cards with their OWN figures, as plain tiles — no Admin drill-down link, no "All sales personnel" wording', async () => {
    act(() => { useAuth.setState({ user: user('SALES_EXECUTIVE'), status: 'authenticated' }); });
    mockDashboard(() => Promise.resolve({ ...summary({ date: '2026-10-24', orders: 2, value: 250 }), todayApproved: { orders: 1, value: 10 } }));
    const { container } = renderAt('/');

    expect(await screen.findByText("Today's Approved Sales")).toBeInTheDocument();
    expect(await screen.findByText('₹250.00')).toBeInTheDocument();
    expect(screen.getByText("Today's Bookings")).toBeInTheDocument();
    expect(screen.queryByText('All sales personnel · All statuses')).not.toBeInTheDocument();
    expect(container.querySelector('a[href^="/orders?bookedOn="]')).toBeNull();
  });
});

describe('P32 — Orders list booking-date banner', () => {
  beforeEach(() => {
    apiGet.mockReset();
    apiList.mockReset();
    apiGet.mockResolvedValue([]);
    act(() => { useAuth.setState({ user: user('SUPER_ADMIN'), status: 'authenticated' }); });
  });

  const row = {
    id: 'o1', orderNumber: 'SO/2026-27/02300', status: 'CANCELLED', source: 'SALES_EXECUTIVE',
    orderDate: '2026-10-23 19:00:00.000', totalAmount: 544.98, totalWeightKg: 10, totalVolumeLtr: 0, itemCount: 2,
    paymentStatus: 'UNPAID', paidAmount: 0, balance: 0, retailer: { id: 'r1', code: 'RTL000001', shopName: 'Demo Stores' },
    // Assigned executive later changed to someone else; the booking column must show who booked it.
    salesExecutive: { id: 'se2', employeeCode: 'SE02', user: { name: 'Reassigned Person' } }, invoice: null, hasPendingRateRequest: false,
    placedBy: { id: 'u-se1', name: 'Demo Exec' },
  };

  it('7. shows the server\'s full-set totals (not this page\'s), India date/time of each booking, and every listed column', async () => {
    apiList.mockResolvedValue({ data: [row], meta: { page: 1, perPage: 25, total: 37, totalPages: 2, totalAmount: 125450 } });
    renderAt('/orders?bookedOn=2026-10-24&bookedBy=SALES_EXECUTIVE');

    expect(await screen.findByText('Booked on 24 Oct 2026')).toBeInTheDocument();
    expect(screen.getByText('All sales personnel · All statuses')).toBeInTheDocument();
    await waitFor(() => expect(screen.getByTestId('booked-total-count')).toHaveTextContent('37'));
    expect(screen.getByTestId('booked-total-amount')).toHaveTextContent('₹1,25,450.00');
    // 19:00 UTC on the 23rd is 00:30 IST on the 24th — shown on its own booking day.
    expect(screen.getByText(/24 Oct 2026.*12:30\s*am/i)).toBeInTheDocument();
    expect(screen.getByText('SO/2026-27/02300')).toBeInTheDocument();
    expect(screen.getByText('Demo Stores')).toBeInTheDocument();
    expect(screen.getByText('Demo Exec')).toBeInTheDocument();
    expect(screen.queryByText('Reassigned Person')).not.toBeInTheDocument();
    expect(screen.getByText('₹544.98')).toBeInTheDocument();
    expect(screen.getAllByText('Cancelled').length).toBeGreaterThan(0);
  });

  it('8. an added status filter is reported in the banner; Clear removes the booking date and scope only', async () => {
    apiList.mockResolvedValue({ data: [], meta: { page: 1, perPage: 25, total: 0, totalPages: 0, totalAmount: 0 } });
    renderAt('/orders?bookedOn=2026-10-24&bookedBy=SALES_EXECUTIVE&status=CANCELLED');

    expect(await screen.findByText('Other filters applied — totals cover the filtered orders')).toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: /clear booking date filter/i }));
    await waitFor(() => expect(screen.getByTestId('location')).toHaveTextContent('/orders?status=CANCELLED'));
    expect(screen.queryByText(/Booked on/)).not.toBeInTheDocument();
  });

  it('10. without bookedBy (a hand-typed link) the banner says it covers every creator, and the assigned executive is shown', async () => {
    apiList.mockResolvedValue({ data: [row], meta: { page: 1, perPage: 25, total: 1, totalPages: 1, totalAmount: 544.98 } });
    renderAt('/orders?bookedOn=2026-10-24');

    expect(await screen.findByText('All bookings (any creator) · All statuses')).toBeInTheDocument();
    expect(await screen.findByText('Reassigned Person')).toBeInTheDocument();
  });

  it('9. list failure: "Totals unavailable", never 0', async () => {
    apiList.mockRejectedValue(new Error('Network Error'));
    renderAt('/orders?bookedOn=2026-10-24');

    expect(await screen.findByText('Totals unavailable')).toBeInTheDocument();
    expect(screen.queryByTestId('booked-total-count')).not.toBeInTheDocument();
  });
});
