import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import * as React from 'react';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi } from 'vitest';

/**
 * P29a — every shop is selectable: alphabetical pages with the total, Load more / scroll, server-side search over the whole
 * company, selected shop kept, report filters never hide shops; unapplied filter changes are announced and downloads keep
 * using the applied filters.
 */

const apiGet = vi.fn();
vi.mock('@/lib/api', async () => {
  const actual = await vi.importActual<typeof import('@/lib/api')>('@/lib/api');
  return { ...actual, apiGet: (...args: unknown[]) => apiGet(...args), getAccessToken: () => 'tok' };
});
vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() } }));

const { ShopOrderReportPage } = await import('@/pages/ShopOrderReportPage');

type Shop = { id: string; name: string; code: string; ownerName: string | null; isActive: boolean; isDeleted: boolean };
const id = (n: number) => `c0000000-0000-4000-8000-${String(n).padStart(12, '0')}`;
// 130 shops, alphabetical by name then code (as the server orders them); two share the name "Mahalaxmi Stores".
const SHOPS: Shop[] = Array.from({ length: 128 }, (_, i) => ({
  id: id(i + 1), name: `Shop ${String(i + 1).padStart(3, '0')}`, code: `R${String(i + 1).padStart(4, '0')}`,
  ownerName: i === 99 ? 'Owner Unique Patil' : null, isActive: i !== 5, isDeleted: i === 6,
}));
SHOPS.push({ id: id(500), name: 'Mahalaxmi Stores', code: 'MS-01', ownerName: 'A. Kulkarni', isActive: true, isDeleted: false });
SHOPS.push({ id: id(501), name: 'Mahalaxmi Stores', code: 'MS-02', ownerName: 'B. Joshi', isActive: true, isDeleted: false });
SHOPS.sort((a, b) => a.name.localeCompare(b.name) || a.code.localeCompare(b.code));
const LAST = SHOPS[SHOPS.length - 1];

function shopsApi(params: Record<string, unknown> | undefined) {
  if (params?.shopId) return Promise.resolve(SHOPS.filter((x) => x.id === params.shopId));
  const q = String(params?.search ?? '').toLowerCase();
  const hits = SHOPS.filter((x) => !q || `${x.name} ${x.code} ${x.ownerName ?? ''}`.toLowerCase().includes(q));
  const page = Number(params?.page); const perPage = Number(params?.perPage);
  return Promise.resolve({ items: hits.slice((page - 1) * perPage, page * perPage), total: hits.length, page, perPage, totalPages: Math.max(1, Math.ceil(hits.length / perPage)), search: q });
}

function report(shop: Shop, statusLabel = 'All statuses') {
  return {
    filter: { shop, from: '2026-10-01', to: '2026-10-22', month: null, statuses: [], periodLabel: '01 Oct 2026 to 22 Oct 2026', statusLabel },
    definitions: { dateBasis: 'Date basis.', valueBasis: 'Value basis.' },
    summary: {
      totalOrders: 1, byStatus: [{ status: 'OUT_FOR_DELIVERY', orders: 1, value: '100.00' }],
      cancelledOrders: 0, cancelledValue: '0.00', rejectedOrders: 0, rejectedValue: '0.00', valuedOrders: 1, orderValue: '100.00', quantityByUnit: [],
    },
    orders: { items: [], total: 1, page: 1, perPage: 25, totalPages: 1 },
    fileNames: { summary: 's.xlsx', details: 'd.xlsx' }, generatedAt: '2026-10-22 10:00:00', businessTimezone: 'Asia/Kolkata',
  };
}

function setup(path = '/shop-order-report') {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(
    <QueryClientProvider client={client}>
      <MemoryRouter initialEntries={[path]}>
        <Routes><Route path="/shop-order-report" element={<ShopOrderReportPage />} /></Routes>
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

const shopCalls = () => apiGet.mock.calls.filter(([u, p]) => u === '/reports/shop-orders/shops' && p?.page !== undefined);
const listbox = () => screen.findByRole('listbox', { name: 'Shops' });
const openPicker = async (user: ReturnType<typeof userEvent.setup>) => {
  await user.click(screen.getByPlaceholderText('Search shop name, code or owner'));
  return listbox();
};

beforeEach(() => {
  apiGet.mockReset();
  apiGet.mockImplementation((url: string, params?: Record<string, unknown>) => {
    if (url === '/reports/shop-orders/shops') return shopsApi(params);
    const s = SHOPS.find((x) => x.id === params?.shopId) ?? SHOPS[0];
    return Promise.resolve(report(s, params?.status ? 'Approved' : 'All statuses'));
  });
});

describe('Shop selector — every retailer reachable', () => {
  it('first page of 50 alphabetical with "Showing 50 of 130 retailers"; Load more and scrolling reach the end', async () => {
    const user = userEvent.setup();
    setup();
    const list = await openPicker(user);
    await waitFor(() => expect(within(list).getAllByRole('option')).toHaveLength(50));
    expect(within(list).getAllByRole('option')[0]).toHaveTextContent(SHOPS[0].name);
    expect(screen.getByText('Showing 50 of 130 retailers')).toBeInTheDocument();
    expect(shopCalls()[0][1]).toMatchObject({ page: 1, perPage: 50, search: '' });

    await user.click(screen.getByRole('button', { name: 'Load more' }));
    await waitFor(() => expect(within(list).getAllByRole('option')).toHaveLength(100));
    expect(screen.getByText('Showing 100 of 130 retailers')).toBeInTheDocument();
    expect(within(list).getByText(SHOPS[60].name)).toBeInTheDocument(); // middle

    // scrolling near the bottom loads the rest
    Object.defineProperty(list, 'scrollHeight', { configurable: true, value: 5000 });
    Object.defineProperty(list, 'clientHeight', { configurable: true, value: 300 });
    list.scrollTop = 4650; fireEvent.scroll(list);
    await waitFor(() => expect(within(list).getAllByRole('option')).toHaveLength(130));
    expect(screen.getByText('Showing 130 of 130 retailers')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Load more' })).not.toBeInTheDocument();

    fireEvent.click(within(list).getByText(LAST.name).closest('[role=option]')!); // last alphabetical shop
    expect(document.getElementById('shop-search')).toHaveTextContent(`${LAST.name}· ${LAST.code}`);
  });

  it('search runs over ALL shops on the server (name, code, owner) — finds shops outside the first page', async () => {
    const user = userEvent.setup();
    setup();
    await openPicker(user);
    await user.type(screen.getByPlaceholderText('Search shop name, code or owner'), 'unique patil');
    const list = await listbox();
    await waitFor(() => expect(within(list).getAllByRole('option')).toHaveLength(1));
    expect(within(list).getByRole('option')).toHaveTextContent('Shop 100');
    expect(screen.getByText('Showing 1 of 1 shops matching “unique patil”')).toBeInTheDocument();
    expect(shopCalls().at(-1)![1]).toMatchObject({ search: 'unique patil', page: 1 });

    await user.clear(screen.getByPlaceholderText('Search shop name, code or owner'));
    await user.type(screen.getByPlaceholderText('Search shop name, code or owner'), 'R0127');
    await waitFor(() => expect(within(list).getAllByRole('option')[0]).toHaveTextContent('Code R0127'));
  });

  it('duplicate names are told apart by code and owner; inactive and deleted shops are labelled', async () => {
    const user = userEvent.setup();
    setup();
    await openPicker(user);
    await user.type(screen.getByPlaceholderText('Search shop name, code or owner'), 'mahalaxmi');
    const list = await listbox();
    await waitFor(() => expect(within(list).getAllByRole('option')).toHaveLength(2));
    const [a, b] = within(list).getAllByRole('option');
    expect(a).toHaveTextContent('Code MS-01 · A. Kulkarni');
    expect(b).toHaveTextContent('Code MS-02 · B. Joshi');
    await user.clear(screen.getByPlaceholderText('Search shop name, code or owner'));
    await user.type(screen.getByPlaceholderText('Search shop name, code or owner'), 'Shop 00');
    await waitFor(() => expect(within(list).getByText('Shop 006').closest('[role=option]')).toHaveTextContent('Inactive'));
    expect(within(list).getByText('Shop 007').closest('[role=option]')).toHaveTextContent('Deleted');
  });

  it('the selected shop stays selected and shown while searching / loading more, and after closing without choosing', async () => {
    const user = userEvent.setup();
    setup(`/shop-order-report?shopId=${SHOPS[3].id}`);
    await waitFor(() => expect(document.getElementById('shop-search')).toHaveTextContent(SHOPS[3].name));
    await user.click(document.getElementById('shop-search')!);
    await user.type(screen.getByPlaceholderText('Search shop name, code or owner'), 'mahalaxmi');
    expect(screen.getByText('Selected:').parentElement).toHaveTextContent(`${SHOPS[3].name}· ${SHOPS[3].code}`);
    await user.keyboard('{Escape}');
    expect(document.getElementById('shop-search')).toHaveTextContent(SHOPS[3].name); // unchanged
  });

  it('the selector never sends report filters: shops with no orders in the period/status are still listed', async () => {
    const user = userEvent.setup();
    setup(`/shop-order-report?shopId=${SHOPS[3].id}&mode=custom&from=2026-10-01&to=2026-10-02&status=CANCELLED`);
    await waitFor(() => expect(document.getElementById('shop-search')).toHaveTextContent(SHOPS[3].name));
    await user.click(document.getElementById('shop-search')!);
    const list = await listbox();
    await waitFor(() => expect(within(list).getAllByRole('option')).toHaveLength(50));
    for (const [, p] of shopCalls()) {
      expect(Object.keys(p as object).sort()).toEqual(['page', 'perPage', 'search']);
    }
  });
});

describe('Unapplied filter changes', () => {
  it('changing Status without Apply shows a notice; downloads keep using the applied filters; Apply clears it', async () => {
    const user = userEvent.setup();
    const fetchMock = vi.fn().mockResolvedValue({ ok: true, blob: () => Promise.resolve(new Blob(['PK'])) });
    vi.stubGlobal('fetch', fetchMock);
    vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => undefined);
    URL.createObjectURL = vi.fn(() => 'blob:x'); URL.revokeObjectURL = vi.fn();

    setup(`/shop-order-report?shopId=${SHOPS[3].id}`);
    await screen.findByText('Order value (excl. cancelled & rejected)');
    expect(screen.queryByText(/Filters changed — not applied yet/)).not.toBeInTheDocument();

    await user.selectOptions(screen.getByLabelText('Status'), 'APPROVED');
    const notice = screen.getByRole('status');
    expect(notice).toHaveTextContent('Filters changed — not applied yet.');
    expect(notice).toHaveTextContent('All statuses'); // what the report on screen actually uses
    expect(screen.getByText(/Out for Delivery: 1/)).toBeInTheDocument(); // the on-screen report is the applied one

    await user.click(screen.getByRole('button', { name: /Download Complete Details/ }));
    await waitFor(() => expect(fetchMock).toHaveBeenCalled());
    expect(String(fetchMock.mock.calls[0][0])).not.toContain('status=');

    await user.click(screen.getByRole('button', { name: 'Apply Filters' }));
    await waitFor(() => expect(screen.queryByText(/Filters changed — not applied yet/)).not.toBeInTheDocument());
    const last = apiGet.mock.calls.filter(([u]) => u === '/reports/shop-orders').at(-1)!;
    expect(last[1]).toMatchObject({ shopId: SHOPS[3].id, status: 'APPROVED' });
    vi.unstubAllGlobals();
  });
});
