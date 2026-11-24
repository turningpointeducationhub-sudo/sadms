import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import * as React from 'react';
import { MemoryRouter, Route, Routes, useLocation } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

/**
 * P29 Shop-wise Order Report page: shop required, period choices → API query, summary/list rendering, expandable
 * items, empty and error states, downloads (all matching records, server file names, error toast).
 */

const apiGet = vi.fn();
vi.mock('@/lib/api', async () => {
  const actual = await vi.importActual<typeof import('@/lib/api')>('@/lib/api');
  return { ...actual, apiGet: (...args: unknown[]) => apiGet(...args), getAccessToken: () => 'tok' };
});
vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() } }));

const { toast } = await import('sonner');
const { ShopOrderReportPage, periodQuery, businessToday } = await import('@/pages/ShopOrderReportPage');

const SHOP = { id: 'c0000000-0000-4000-8000-000000000001', name: 'ABC Kirana', code: 'ABC-01', ownerName: 'R. Test', isActive: true, isDeleted: false };
const SHOP2 = { ...SHOP, id: 'c0000000-0000-4000-8000-000000000002', code: 'ABC-02' };

/** The shop endpoint: lookup by id → array (P29 contract); with page → one alphabetical page with the total (P29a). */
function shopsApi(params: Record<string, unknown> | undefined, all = [SHOP, SHOP2]) {
  if (params?.shopId) return Promise.resolve(all.filter((x) => x.id === params.shopId));
  const q = String(params?.search ?? '').toLowerCase();
  const hits = all.filter((x) => !q || `${x.name} ${x.code} ${x.ownerName ?? ''}`.toLowerCase().includes(q));
  const page = Number(params?.page ?? 1); const perPage = Number(params?.perPage ?? 50);
  return Promise.resolve({ items: hits.slice((page - 1) * perPage, page * perPage), total: hits.length, page, perPage, totalPages: Math.max(1, Math.ceil(hits.length / perPage)), search: q });
}

function report(overrides: Record<string, unknown> = {}) {
  return {
    filter: { shop: SHOP, from: '2026-10-01', to: '2026-10-22', month: null, statuses: [], periodLabel: '01 Oct 2026 to 22 Oct 2026', statusLabel: 'All statuses' },
    definitions: { dateBasis: 'Date basis: order placed date.', valueBasis: 'Order value excludes Cancelled and Rejected.' },
    summary: {
      totalOrders: 3,
      byStatus: [
        { status: 'PENDING', orders: 1, value: '200.00' }, { status: 'DELIVERED', orders: 1, value: '1050.00' },
        { status: 'CANCELLED', orders: 1, value: '300.00' },
      ],
      cancelledOrders: 1, cancelledValue: '300.00', rejectedOrders: 0, rejectedValue: '0.00',
      valuedOrders: 2, orderValue: '1250.00',
      quantityByUnit: [{ unitCode: 'KG', quantity: '17.000', lines: 3 }, { unitCode: 'LTR', quantity: '2.500', lines: 1 }],
    },
    orders: {
      items: [{
        id: 'o1', orderNumber: 'SO/TEST/00001', orderDate: '2026-10-01 00:00:00', status: 'DELIVERED', source: 'SALES_EXECUTIVE',
        salesperson: { name: 'Ravi Testkar', employeeCode: 'EMP-01' }, placedBy: 'Ravi Testkar', itemCount: 2, totalAmount: '1050.00',
        items: [
          { id: 'i1', productName: 'Rice 5 KG', sku: 'RICE-5', unitCode: 'KG', quantity: '15.000', rate: '50.00', discountPercent: '0.00', discountAmount: '0.00', taxRate: '0.00', taxAmount: '0.00', lineTotal: '750.00', isFreeItem: false },
          { id: 'i2', productName: 'Oil 1 L', sku: 'OIL-1', unitCode: 'LTR', quantity: '2.500', rate: '120.00', discountPercent: '0.00', discountAmount: '0.00', taxRate: '5.00', taxAmount: '15.00', lineTotal: '300.00', isFreeItem: false },
        ],
      }],
      total: 3, page: 1, perPage: 25, totalPages: 1,
    },
    fileNames: { summary: 'Shop_Order_Summary_ABC_Kirana_2026-10-01_to_2026-10-22.xlsx', details: 'Shop_Order_Details_ABC_Kirana_2026-10-01_to_2026-10-22.xlsx' },
    generatedAt: '2026-10-22 10:00:00',
    businessTimezone: 'Asia/Kolkata',
    ...overrides,
  };
}

let lastSearch = '';
function LocationProbe() {
  lastSearch = useLocation().search;
  return null;
}

function setup(path = '/shop-order-report') {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(
    <QueryClientProvider client={client}>
      <MemoryRouter initialEntries={[path]}>
        <Routes>
          <Route path="/shop-order-report" element={<><ShopOrderReportPage /><LocationProbe /></>} />
        </Routes>
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

function reportCalls() {
  return apiGet.mock.calls.filter(([url]) => url === '/reports/shop-orders');
}

beforeEach(() => {
  apiGet.mockReset();
  apiGet.mockImplementation((url: string, params?: Record<string, unknown>) => {
    if (url === '/reports/shop-orders/shops') return shopsApi(params);
    return Promise.resolve(report());
  });
  vi.mocked(toast.error).mockReset();
});
afterEach(() => vi.restoreAllMocks());

async function pickShop(user: ReturnType<typeof userEvent.setup>, code = 'ABC-01') {
  await user.click(screen.getByPlaceholderText('Search shop name, code or owner'));
  await user.type(screen.getByPlaceholderText('Search shop name, code or owner'), 'ABC');
  const option = await within(await screen.findByRole('listbox')).findByRole('option', { name: new RegExp(code) });
  fireEvent.click(option);
}

describe('periodQuery / businessToday', () => {
  const now = new Date('2026-10-21T19:00:00Z'); // 22 Oct 00:30 in India
  it('uses the India date, not UTC', () => expect(businessToday(now)).toBe('2026-10-22'));
  it('This Month = 1st to today', () => expect(periodQuery('thisMonth', {}, now)).toEqual({ from: '2026-10-01', to: '2026-10-22' }));
  it('Last Month = complete previous month, across a year end', () => {
    expect(periodQuery('lastMonth', {}, now)).toEqual({ month: '2026-09' });
    expect(periodQuery('lastMonth', {}, new Date('2027-01-05T06:00:00Z'))).toEqual({ month: '2026-12' });
  });
  it('Month & Year and Custom pass through', () => {
    expect(periodQuery('month', { month: '2026-07' }, now)).toEqual({ month: '2026-07' });
    expect(periodQuery('custom', { from: '2026-10-01', to: '2026-10-05' }, now)).toEqual({ from: '2026-10-01', to: '2026-10-05' });
  });
});

describe('ShopOrderReportPage', () => {
  it('asks for a shop first and does not call the report without one', async () => {
    const user = userEvent.setup();
    setup();
    expect(screen.getByText('Select a shop to see its orders')).toBeInTheDocument();
    await user.click(screen.getByRole('button', { name: 'Apply Filters' }));
    expect(await screen.findByText('Select a shop to generate the report.')).toBeInTheDocument();
    expect(reportCalls()).toHaveLength(0);
  });

  it('shows shop code next to duplicate names; applies shop id + This Month by default', async () => {
    const user = userEvent.setup();
    setup();
    await user.click(screen.getByPlaceholderText('Search shop name, code or owner'));
    const options = await within(await screen.findByRole('listbox')).findAllByRole('option');
    expect(options.map((o) => o.textContent)).toEqual([expect.stringContaining('ABC-01'), expect.stringContaining('ABC-02')]);
    fireEvent.click(options[1]);
    await user.click(screen.getByRole('button', { name: 'Apply Filters' }));
    await waitFor(() => expect(reportCalls().length).toBeGreaterThan(0));
    const params = reportCalls().at(-1)![1] as Record<string, unknown>;
    expect(params.shopId).toBe(SHOP2.id);
    expect(params.from).toBe(`${businessToday().slice(0, 7)}-01`);
    expect(params.to).toBe(businessToday());
    expect(lastSearch).toContain(`shopId=${SHOP2.id}`);
  });

  it('Month & Year sends month=YYYY-MM; custom range validates reversed dates before calling', async () => {
    const user = userEvent.setup();
    setup();
    await pickShop(user);
    await user.click(screen.getByRole('button', { name: 'Month & Year' }));
    await user.selectOptions(screen.getByLabelText('Month'), '07');
    await user.click(screen.getByRole('button', { name: 'Apply Filters' }));
    await waitFor(() => expect((reportCalls().at(-1)![1] as Record<string, unknown>).month).toMatch(/^\d{4}-07$/));

    const before = reportCalls().length;
    await user.click(screen.getByRole('button', { name: 'Custom Range' }));
    fireEvent.change(screen.getByLabelText('From date'), { target: { value: '2026-10-10' } });
    fireEvent.change(screen.getByLabelText('To date (included)'), { target: { value: '2026-10-01' } });
    await user.click(screen.getByRole('button', { name: 'Apply Filters' }));
    expect(screen.getByText('The To date must be on or after the From date.')).toBeInTheDocument();
    expect(reportCalls()).toHaveLength(before);
  });

  it('preselected shop from the URL (Retailers shortcut) loads the report and labels the picker', async () => {
    setup(`/shop-order-report?shopId=${SHOP.id}`);
    expect(await screen.findByText('Order value (excl. cancelled & rejected)')).toBeInTheDocument();
    expect(reportCalls()[0][1]).toMatchObject({ shopId: SHOP.id });
    expect(screen.getAllByText('ABC Kirana').length).toBeGreaterThan(0);
  });

  it('renders summary (cancelled separate, units separate, date basis) and expandable items with recorded rates', async () => {
    const user = userEvent.setup();
    setup(`/shop-order-report?shopId=${SHOP.id}`);
    await screen.findAllByRole('link', { name: 'SO/TEST/00001' });
    expect(screen.getByText(/1,250\.00/)).toBeInTheDocument();
    expect(screen.getByText('Cancelled', { selector: 'p' })).toBeInTheDocument();
    expect(screen.getByText('17 KG')).toBeInTheDocument();
    expect(screen.getByText('2.5 LTR')).toBeInTheDocument();
    expect(screen.getByText(/Date basis: order placed date/)).toBeInTheDocument();
    for (const link of screen.getAllByRole('link', { name: 'SO/TEST/00001' })) expect(link).toHaveAttribute('href', '/orders/o1');
    expect(screen.queryByText('Rice 5 KG')).not.toBeInTheDocument();
    expect(within(screen.getByRole('list', { name: 'Orders' })).getByText('Delivered')).toBeInTheDocument(); // phone card shows status
    await user.click(screen.getByRole('button', { name: 'Show items of SO/TEST/00001' }));
    expect(screen.getAllByText('Rice 5 KG')).toHaveLength(2); // desktop row + phone card share the toggle
    const row = screen.getAllByText('Rice 5 KG').map((el) => el.closest('tr')).find(Boolean)!;
    const card = screen.getAllByText('Rice 5 KG').map((el) => el.closest('li')).find(Boolean)!;
    expect(within(card).getByText(/15 KG × ₹50\.00 \/ KG/)).toBeInTheDocument(); // phone: stacked line, recorded rate
    expect(within(row).getByText(/50\.00 \/ KG/)).toBeInTheDocument();
    expect(within(row).getByText('15 KG')).toBeInTheDocument();
  });

  it('empty state when the shop has no orders; details download disabled', async () => {
    apiGet.mockImplementation((url: string, params?: Record<string, unknown>) => (url === '/reports/shop-orders/shops' ? shopsApi(params, [SHOP]) : Promise.resolve(report({
      summary: { ...report().summary, totalOrders: 0, byStatus: [], valuedOrders: 0, orderValue: '0.00', cancelledOrders: 0, cancelledValue: '0.00', quantityByUnit: [] },
      orders: { items: [], total: 0, page: 1, perPage: 25, totalPages: 1 },
    }))));
    setup(`/shop-order-report?shopId=${SHOP.id}`);
    expect(await screen.findByText('No orders for this shop in this period')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: /Download Complete Details/ })).toBeDisabled();
  });

  it('server validation error is shown, not a blank page', async () => {
    const { ApiError } = await import('@/lib/api');
    apiGet.mockImplementation(() => Promise.reject(new ApiError({ code: 'VALIDATION_ERROR', message: 'The submitted data is invalid.', details: { to: ['Choose a range of at most 366 days.'] } } as never)));
    setup(`/shop-order-report?shopId=${SHOP.id}&mode=custom&from=2024-01-01&to=2026-10-01`);
    expect(await screen.findByText('Choose a range of at most 366 days.')).toBeInTheDocument();
  });

  it('a rejected filter keeps the selected shop and the entered dates; correcting the date re-runs without reselecting', async () => {
    const user = userEvent.setup();
    const { ApiError } = await import('@/lib/api');
    apiGet.mockImplementation((url: string, params?: Record<string, unknown>) => {
      if (url === '/reports/shop-orders/shops') return shopsApi(params);
      if (params?.from === '2024-01-01') {
        return Promise.reject(new ApiError({ code: 'VALIDATION_ERROR', message: 'The submitted data is invalid.', details: { to: ['Choose a range of at most 366 days.'] } } as never));
      }
      return Promise.resolve(report());
    });
    setup(`/shop-order-report?shopId=${SHOP2.id}&mode=custom&from=2024-01-01&to=2026-10-01&status=DELIVERED`);
    expect(await screen.findByText('Choose a range of at most 366 days.')).toBeInTheDocument();
    expect(screen.getByText('Check the filters')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Try again' })).not.toBeInTheDocument();
    // shop still selected (name + code), filters still as entered
    await waitFor(() => expect(document.getElementById('shop-search')).toHaveTextContent('ABC Kirana· ABC-02'));
    expect(document.getElementById('shop-search')!.tagName).toBe('BUTTON'); // selected shop shown, not an empty search box
    expect(screen.getByLabelText('From date')).toHaveValue('2024-01-01');
    expect(screen.getByLabelText('To date (included)')).toHaveValue('2026-10-01');
    expect(screen.getByLabelText('Status')).toHaveValue('DELIVERED');
    expect(screen.getByRole('button', { name: 'Custom Range' })).toHaveAttribute('aria-pressed', 'true');
    // correct only the From date and apply — no shop reselection
    fireEvent.change(screen.getByLabelText('From date'), { target: { value: '2026-01-01' } });
    await user.click(screen.getByRole('button', { name: 'Apply Filters' }));
    await waitFor(() => expect(reportCalls().at(-1)![1]).toMatchObject({ shopId: SHOP2.id, from: '2026-01-01', to: '2026-10-01', status: 'DELIVERED' }));
    expect(await screen.findByText('Order value (excl. cancelled & rejected)')).toBeInTheDocument();
    expect(screen.queryByText('Choose a range of at most 366 days.')).not.toBeInTheDocument();
  });

  it('an unknown or other-company shop id in the link is reported, not shown as a blank picker', async () => {
    const { ApiError } = await import('@/lib/api');
    apiGet.mockImplementation((url: string) => (url === '/reports/shop-orders/shops'
      ? Promise.resolve([])
      : Promise.reject(new ApiError({ code: 'NOT_FOUND', message: 'Shop not found.' } as never))));
    setup('/shop-order-report?shopId=d0000000-0000-4000-8000-000000000009');
    expect(await screen.findByText('That shop was not found. Select a shop.')).toBeInTheDocument();
  });

  it('downloads use the applied filters without page/perPage and the server file name; errors toast', async () => {
    const user = userEvent.setup();
    const fetchMock = vi.fn().mockResolvedValue({ ok: true, blob: () => Promise.resolve(new Blob(['PK'])) });
    vi.stubGlobal('fetch', fetchMock);
    const click = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => undefined);
    URL.createObjectURL = vi.fn(() => 'blob:x');
    URL.revokeObjectURL = vi.fn();

    setup(`/shop-order-report?shopId=${SHOP.id}&page=2`);
    await screen.findAllByRole('link', { name: 'SO/TEST/00001' });
    await user.click(screen.getByRole('button', { name: /Download Complete Details/ }));
    await waitFor(() => expect(fetchMock).toHaveBeenCalled());
    const url = String(fetchMock.mock.calls[0][0]);
    expect(url).toContain('/reports/shop-orders/details.xlsx?');
    expect(url).toContain(`shopId=${SHOP.id}`);
    expect(url).not.toContain('page');
    expect(click).toHaveBeenCalled();

    fetchMock.mockResolvedValueOnce({ ok: false, json: () => Promise.resolve({ error: { message: 'This selection has 6000 orders' } }) });
    await user.click(screen.getByRole('button', { name: /Download Summary/ }));
    await waitFor(() => expect(toast.error).toHaveBeenCalledWith('This selection has 6000 orders'));
    vi.unstubAllGlobals();
  });

  it('Reset clears the applied shop and returns to the prompt', async () => {
    const user = userEvent.setup();
    setup(`/shop-order-report?shopId=${SHOP.id}`);
    await screen.findAllByRole('link', { name: 'SO/TEST/00001' });
    await user.click(screen.getByRole('button', { name: 'Reset' }));
    expect(await screen.findByText('Select a shop to see its orders')).toBeInTheDocument();
    expect(lastSearch).toBe('');
  });
});
