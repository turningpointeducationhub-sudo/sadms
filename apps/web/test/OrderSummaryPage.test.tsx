import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import * as React from 'react';
import { MemoryRouter } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

/**
 * Order Summary page — tabs, metric toggle, UOM breakdown, filter state.
 *
 * Calls the exact same GET /reports/sales ReportsPage.tsx already calls
 * (dimension=retailer|product|salesExecutive); these tests pin the
 * frontend mapping onto that existing contract, not a new backend shape.
 */

const apiGet = vi.fn();

vi.mock('@/lib/api', async () => {
  const actual = await vi.importActual<typeof import('@/lib/api')>('@/lib/api');
  return { ...actual, apiGet: (...args: unknown[]) => apiGet(...args) };
});

vi.mock('sonner', () => ({
  toast: { success: vi.fn(), error: vi.fn() },
}));

const { toast } = await import('sonner');

const { OrderSummaryPage } = await import('@/pages/OrderSummaryPage');
const { useAuth } = await import('@/store/auth');

function adminUser() {
  return {
    id: 'u1', tenantId: 't1', name: 'Admin', email: 'admin@sfa.test', phone: null,
    role: 'SUPER_ADMIN' as const, status: 'ACTIVE' as const, avatarUrl: null,
    mustChangePassword: false, salesExecutiveId: null, retailerId: null,
  };
}

const retailerReport = {
  dimension: 'retailer', dimensionLabel: 'Retailer', from: '2026-06-01', to: '2026-06-30',
  rows: [{
    key: 'r1', name: 'Shop One', detail: 'SHOP1',
    orders: 3, quantity: 170, weightKg: 120, volumeLtr: 0, revenue: 1700, averageOrderValue: 566.67,
    quantityByUnitCode: [{ unitCode: 'KG', quantity: 120 }, { unitCode: 'PCS', quantity: 50 }],
  }],
  totals: {
    orders: 3, quantity: 170, weightKg: 120, volumeLtr: 0, revenue: 1700, averageOrderValue: 566.67,
    quantityByUnitCode: [{ unitCode: 'KG', quantity: 120 }, { unitCode: 'PCS', quantity: 50 }],
  },
  pagination: { page: 1, perPage: 25, totalGroups: 2, totalPages: 2 },
  generatedAt: '2026-06-30T00:00:00Z',
};

const productReport = {
  dimension: 'product', dimensionLabel: 'Product', from: '2026-06-01', to: '2026-06-30',
  rows: [{
    key: 'p1', name: 'Rice Bag', detail: 'RICE-01',
    orders: 2, quantity: 120, weightKg: 120, volumeLtr: 0, revenue: 1200, averageOrderValue: 600,
    quantityByUnitCode: [{ unitCode: 'KG', quantity: 120 }],
  }],
  totals: {
    orders: 2, quantity: 120, weightKg: 120, volumeLtr: 0, revenue: 1200, averageOrderValue: 600,
    quantityByUnitCode: [{ unitCode: 'KG', quantity: 120 }],
  },
  pagination: { page: 1, perPage: 25, totalGroups: 1, totalPages: 1 },
  generatedAt: '2026-06-30T00:00:00Z',
};

function setup(initialEntries: string[] = ['/order-summary']) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(
    <QueryClientProvider client={client}>
      <MemoryRouter initialEntries={initialEntries}>
        <OrderSummaryPage />
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

describe('OrderSummaryPage', () => {
  beforeEach(() => {
    apiGet.mockReset();
    apiGet.mockImplementation((url: string, params?: Record<string, unknown>) => {
      if (url === '/sales-executives/options' || url === '/retailers/options' || url === '/masters/routes/options') {
        return Promise.resolve([]);
      }
      if (url === '/reports/sales') {
        return Promise.resolve(params?.dimension === 'product' ? productReport : retailerReport);
      }
      return Promise.resolve([]);
    });
    document.cookie = '';
    useAuth.setState({ user: adminUser(), status: 'authenticated' });
  });

  it('13. tabs map to the correct backend dimension param', async () => {
    setup();

    await waitFor(() => expect(apiGet).toHaveBeenCalledWith('/reports/sales', expect.objectContaining({ dimension: 'retailer' })));

    await userEvent.click(screen.getByRole('button', { name: 'By Product' }));
    await waitFor(() => expect(apiGet).toHaveBeenCalledWith('/reports/sales', expect.objectContaining({ dimension: 'product' })));

    await userEvent.click(screen.getByRole('button', { name: 'By Salesperson' }));
    await waitFor(() => expect(apiGet).toHaveBeenCalledWith('/reports/sales', expect.objectContaining({ dimension: 'salesExecutive' })));
  });

  it('14. Value/Volume toggle switches the KPI row and table columns', async () => {
    setup();
    await screen.findByText('Shop One');

    // Value mode (default): financial KPIs and columns. ("Total Value" and
    // "Average Order Value" each appear twice — once as a StatCard label,
    // once as a table column header — so the column-header query is the
    // precise one; getAllByText only pins that the KPI card text exists too.
    expect(screen.getAllByText('Total Value').length).toBeGreaterThan(0);
    expect(screen.getAllByText('Average Order Value').length).toBeGreaterThan(0);
    expect(screen.getByRole('columnheader', { name: 'Total Value' })).toBeInTheDocument();
    expect(screen.queryByRole('columnheader', { name: 'Weight (KG)' })).not.toBeInTheDocument();

    await userEvent.click(screen.getByRole('button', { name: 'volume' }));

    await waitFor(() => {
      expect(screen.getByRole('columnheader', { name: 'Weight (KG)' })).toBeInTheDocument();
      expect(screen.getByRole('columnheader', { name: 'Quantity by UOM' })).toBeInTheDocument();
    });
    expect(screen.queryByRole('columnheader', { name: 'Total Value' })).not.toBeInTheDocument();
  });

  it('15. quantityByUnitCode displays KG and PCS as separate chips, never combined', async () => {
    setup();
    await userEvent.click(screen.getByRole('button', { name: 'volume' }));

    await waitFor(() => expect(screen.getByRole('columnheader', { name: 'Quantity by UOM' })).toBeInTheDocument());

    // Row-level chips, scoped to the table body so this only asserts on the
    // per-retailer breakdown (the report-wide KPI card below repeats the
    // same two figures for this fixture's single-row data, by design).
    const table = screen.getByRole('table');
    expect(await within(table).findByText('120 KG')).toBeInTheDocument();
    expect(within(table).getByText('50 PCS')).toBeInTheDocument();
    // No combined "170" figure is shown anywhere as a volume KPI.
    expect(screen.queryByText('170 KG')).not.toBeInTheDocument();
    expect(screen.queryByText(/^170\s/)).not.toBeInTheDocument();

    // Report-wide KPI chips (the "Quantity by unit" card) show the same
    // UOM-separated breakdown, never merged into one scalar.
    expect(screen.getByText('Quantity by unit')).toBeInTheDocument();
    expect(screen.getAllByText('120 KG').length).toBeGreaterThan(0);
    expect(screen.getAllByText('50 PCS').length).toBeGreaterThan(0);
  });

  it('16. filters are preserved across a tab switch', async () => {
    setup();
    await screen.findByText('Shop One');

    const statusSelect = screen.getByLabelText('Status');
    await userEvent.selectOptions(statusSelect, 'DELIVERED');

    await waitFor(() =>
      expect(apiGet).toHaveBeenCalledWith('/reports/sales', expect.objectContaining({ status: 'DELIVERED', dimension: 'retailer' })));

    await userEvent.click(screen.getByRole('button', { name: 'By Product' }));

    await waitFor(() =>
      expect(apiGet).toHaveBeenCalledWith('/reports/sales', expect.objectContaining({ status: 'DELIVERED', dimension: 'product' })));
  });

  it('17. filter row and KPI row use wrap/scroll classes, not a fixed desktop-only layout', async () => {
    const { container } = setup();
    await screen.findByText('Shop One');

    const filterRow = container.querySelector('.flex.flex-wrap.items-end.gap-3');
    expect(filterRow).not.toBeNull();

    const kpiRow = container.querySelector('.grid.gap-3.sm\\:grid-cols-2.xl\\:grid-cols-3');
    expect(kpiRow).not.toBeNull();

    // DataTable wraps its own <table> in a horizontal-scroll container.
    const scrollWrap = container.querySelector('.overflow-x-auto');
    expect(scrollWrap).not.toBeNull();
  });

  it('18. sends page and perPage to the backend, defaulting to page 1 / perPage 25', async () => {
    setup();

    await waitFor(() =>
      expect(apiGet).toHaveBeenCalledWith('/reports/sales', expect.objectContaining({ page: '1', perPage: '25' })));
  });

  it('19. pagination controls advance the page', async () => {
    setup();
    await screen.findByText('Shop One');

    const nextButton = await screen.findByRole('button', { name: 'Next page' });
    await userEvent.click(nextButton);

    await waitFor(() =>
      expect(apiGet).toHaveBeenCalledWith('/reports/sales', expect.objectContaining({ page: '2' })));
  });

  it('20. changing a filter resets the page back to 1', async () => {
    setup(['/order-summary?page=3']);
    await screen.findByText('Shop One');

    await waitFor(() =>
      expect(apiGet).toHaveBeenCalledWith('/reports/sales', expect.objectContaining({ page: '3' })));

    const statusSelect = screen.getByLabelText('Status');
    await userEvent.selectOptions(statusSelect, 'DELIVERED');

    await waitFor(() => {
      const lastCall = apiGet.mock.calls.filter(([url]) => url === '/reports/sales').at(-1);
      expect(lastCall?.[1]).toMatchObject({ page: '1', status: 'DELIVERED' });
    });
  });

  it('21. status filter default label is accurate, not the old misleading "Delivered pipeline" copy', async () => {
    setup();
    await screen.findByText('Shop One');

    expect(screen.getByRole('option', { name: 'Fulfilled statuses (default)' })).toBeInTheDocument();
    expect(screen.queryByText(/delivered pipeline/i)).not.toBeInTheDocument();
  });
});

describe('OrderSummaryPage — Download Detailed Excel', () => {
  const fetchMock = vi.fn();

  beforeEach(() => {
    apiGet.mockReset();
    apiGet.mockImplementation((url: string, params?: Record<string, unknown>) => {
      if (url === '/sales-executives/options' || url === '/retailers/options' || url === '/masters/routes/options') {
        return Promise.resolve([]);
      }
      if (url === '/reports/sales') {
        return Promise.resolve(params?.dimension === 'product' ? productReport : retailerReport);
      }
      return Promise.resolve([]);
    });
    useAuth.setState({ user: adminUser(), status: 'authenticated' });

    fetchMock.mockReset();
    vi.stubGlobal('fetch', fetchMock);

    // jsdom does not implement these — the download flow calls them
    // unconditionally, so a bare stub is enough for tests that never
    // inspect the resulting blob URL itself.
    if (!URL.createObjectURL) {
      URL.createObjectURL = vi.fn(() => 'blob:mock');
      URL.revokeObjectURL = vi.fn();
    }
    vi.spyOn(URL, 'createObjectURL').mockReturnValue('blob:mock');
    vi.spyOn(URL, 'revokeObjectURL').mockImplementation(() => {});
    vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {});

    vi.mocked(toast.error).mockClear();
  });

  afterEach(() => {
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
  });

  function mockSuccessfulDownload() {
    fetchMock.mockResolvedValue({
      ok: true,
      blob: () => Promise.resolve(new Blob(['fake xlsx bytes'])),
    });
  }

  it('29. button is visible for SUPER_ADMIN', async () => {
    mockSuccessfulDownload();
    setup();
    await screen.findByText('Shop One');

    expect(screen.getByRole('button', { name: /download detailed excel/i })).toBeInTheDocument();
  });

  it('30. export request uses the current on-screen filters', async () => {
    mockSuccessfulDownload();
    // Explicit from/to via the URL rather than relying on the component's
    // default (today's date) — deterministic regardless of when this runs.
    setup(['/order-summary?from=2026-06-01&to=2026-06-30']);
    await screen.findByText('Shop One');

    await userEvent.selectOptions(screen.getByLabelText('Status'), 'DELIVERED');
    await userEvent.click(screen.getByRole('button', { name: /download detailed excel/i }));

    await waitFor(() => expect(fetchMock).toHaveBeenCalled());
    const requestedUrl = fetchMock.mock.calls[0][0] as string;
    expect(requestedUrl).toContain('/order-summary/export.xlsx');
    expect(requestedUrl).toContain('status=DELIVERED');
    expect(requestedUrl).toContain('from=2026-06-01');
    expect(requestedUrl).toContain('to=2026-06-30');
  });

  it('31. pagination params (page/perPage) are never sent to the export', async () => {
    mockSuccessfulDownload();
    setup(['/order-summary?page=3&perPage=25']);
    await screen.findByText('Shop One');

    await userEvent.click(screen.getByRole('button', { name: /download detailed excel/i }));

    await waitFor(() => expect(fetchMock).toHaveBeenCalled());
    const requestedUrl = fetchMock.mock.calls[0][0] as string;
    expect(requestedUrl).not.toContain('page=');
    expect(requestedUrl).not.toContain('perPage=');
    // Also confirms it's a distinct request from the view/dimension export —
    // no `dimension` or `sortBy` param, which only mean something there.
    expect(requestedUrl).not.toContain('dimension=');
    expect(requestedUrl).not.toContain('sortBy=');
  });

  it('32. shows a loading state while the export is in flight', async () => {
    let resolveFetch!: (value: unknown) => void;
    fetchMock.mockReturnValue(new Promise((resolve) => { resolveFetch = resolve; }));

    setup();
    await screen.findByText('Shop One');

    const button = screen.getByRole('button', { name: /download detailed excel/i });
    await userEvent.click(button);

    expect(await screen.findByRole('button', { name: /preparing/i })).toBeInTheDocument();

    resolveFetch({ ok: true, blob: () => Promise.resolve(new Blob(['x'])) });

    await waitFor(() =>
      expect(screen.getByRole('button', { name: /download detailed excel/i })).toBeInTheDocument());
  });

  it('33. a successful export creates an object URL and clicks a download link', async () => {
    mockSuccessfulDownload();
    setup();
    await screen.findByText('Shop One');

    await userEvent.click(screen.getByRole('button', { name: /download detailed excel/i }));

    await waitFor(() => expect(URL.createObjectURL).toHaveBeenCalled());
    expect(HTMLAnchorElement.prototype.click).toHaveBeenCalled();
    expect(URL.revokeObjectURL).toHaveBeenCalledWith('blob:mock');
  });

  it('34. a failed export shows a clean error toast, not a silent failure or a crash', async () => {
    fetchMock.mockResolvedValue({
      ok: false,
      json: () => Promise.resolve({ error: { message: 'This range has 6000 orders, above the 5,000-order export limit.' } }),
    });

    setup();
    await screen.findByText('Shop One');

    await userEvent.click(screen.getByRole('button', { name: /download detailed excel/i }));

    await waitFor(() =>
      expect(toast.error).toHaveBeenCalledWith(expect.stringContaining('5,000-order export limit')));
    // No download attempted on failure.
    expect(URL.createObjectURL).not.toHaveBeenCalled();
  });
});
