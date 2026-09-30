import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, configure, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import * as React from 'react';
import { MemoryRouter } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi } from 'vitest';

/** Payment / Collection Summary — Part B of the same feature. */

// This page's initial render fires three concurrent apiGet calls (options
// x2 + the report itself); the default 1000ms findBy*/waitFor timeout is
// occasionally too tight for all three plus a re-render to settle in a
// shared test run, confirmed by an isolated debug run that resolves
// correctly given a little more headroom.
configure({ asyncUtilTimeout: 3000 });

const apiGet = vi.fn();

vi.mock('@/lib/api', async () => {
  const actual = await vi.importActual<typeof import('@/lib/api')>('@/lib/api');

  return { ...actual, apiGet: (...args: unknown[]) => apiGet(...args) };
});

const { PaymentCollectionSummaryPage } = await import('@/pages/PaymentCollectionSummaryPage');
const { useAuth } = await import('@/store/auth');

function adminUser() {
  return {
    id: 'u1', tenantId: 't1', name: 'Admin', email: 'admin@sfa.test', phone: null,
    role: 'SUPER_ADMIN' as const, status: 'ACTIVE' as const, avatarUrl: null,
    mustChangePassword: false, salesExecutiveId: null, retailerId: null,
  };
}

const executiveOptions = [{ id: 'se-amar', label: 'Amar Patil', sublabel: 'EMP001' }];
const retailerOptions = [{ id: 'r-shop-two', label: 'Shop Two', sublabel: 'SHOP2' }];

function emptyResult() {
  return {
    summary: { totalSales: 0, totalReceived: 0, totalOutstanding: 0, paidCount: 0, partialCount: 0, unpaidCount: 0 },
    rows: [],
    pagination: { page: 1, perPage: 25, total: 0, totalPages: 0 },
  };
}

function sampleResult() {
  return {
    // Deliberately distinct from every row's totalAmount/paidAmount/balance
    // below (1000, 1490.4, etc.) — this is a mock, not a reconciled figure,
    // and overlapping values would make card and table-cell text ambiguous
    // to query for in the same rendered page.
    summary: { totalSales: 9999.99, totalReceived: 8888.88, totalOutstanding: 1111.11, paidCount: 1, partialCount: 1, unpaidCount: 1 },
    rows: [
      {
        orderId: 'o1', orderNumber: 'SO/1', orderDate: '2026-09-01T10:00:00.000Z',
        retailerId: 'r1', retailerName: 'Shop One', salespersonId: 'se-amar', salespersonName: 'Amar Patil',
        orderStatus: 'APPROVED', totalAmount: 1000, paidAmount: 0, balance: 1000, paymentStatus: 'UNPAID', lastPaymentDate: null,
      },
      {
        orderId: 'o2', orderNumber: 'SO/2', orderDate: '2026-09-02T10:00:00.000Z',
        retailerId: 'r2', retailerName: 'Shop Two', salespersonId: 'se-amar', salespersonName: 'Amar Patil',
        orderStatus: 'DELIVERED', totalAmount: 1000, paidAmount: 1000, balance: 0, paymentStatus: 'PAID', lastPaymentDate: '2026-09-03T10:00:00.000Z',
      },
      {
        orderId: 'o3', orderNumber: 'SO/3', orderDate: '2026-09-03T10:00:00.000Z',
        retailerId: 'r1', retailerName: 'Shop One', salespersonId: null, salespersonName: null,
        orderStatus: 'PACKED', totalAmount: 1490.4, paidAmount: 0, balance: 1490.4, paymentStatus: 'PARTIAL', lastPaymentDate: '2026-09-04T10:00:00.000Z',
      },
    ],
    pagination: { page: 1, perPage: 25, total: 3, totalPages: 1 },
  };
}

function setup(initialEntries: string[] = ['/payment-summary']) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });

  return render(
    <QueryClientProvider client={client}>
      <MemoryRouter initialEntries={initialEntries}>
        <PaymentCollectionSummaryPage />
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

describe('PaymentCollectionSummaryPage', () => {
  beforeEach(() => {
    apiGet.mockReset();
    act(() => { useAuth.setState({ user: adminUser(), status: 'authenticated' }); });
    apiGet.mockImplementation((url: string) => {
      if (url === '/sales-executives/options') return Promise.resolve(executiveOptions);
      if (url === '/retailers/options') return Promise.resolve(retailerOptions);
      if (url === '/reports/payment-summary') return Promise.resolve(sampleResult());

      return Promise.resolve([]);
    });
  });

  it('5. summary cards render the six figures from the response', async () => {
    setup();

    // "Total Sales" (the static label) renders before the API resolves, so
    // waiting on it alone would race the actual figure, which starts as a
    // loading skeleton — find the dynamic value itself instead.
    expect(await screen.findByText('₹9,999.99')).toBeInTheDocument();
    expect(screen.getByText('Total Sales')).toBeInTheDocument();
    expect(screen.getByText('Total Received')).toBeInTheDocument();
    expect(screen.getByText('₹8,888.88')).toBeInTheDocument();
    expect(screen.getByText('Total Outstanding')).toBeInTheDocument();
    expect(screen.getByText('₹1,111.11')).toBeInTheDocument();
    expect(screen.getByText('Fully Paid')).toBeInTheDocument();
    expect(screen.getByText('Partially Paid')).toBeInTheDocument();
    // 'Unpaid' also appears as an <option> in the Payment status filter —
    // just confirm the StatCard label is present somewhere, not uniquely.
    expect(screen.getAllByText('Unpaid').length).toBeGreaterThanOrEqual(1);
  });

  it('5b. the summary grid uses the 2xl six-column breakpoint, not xl', async () => {
    setup();
    await screen.findByText('₹9,999.99');

    const grid = screen.getByText('Total Sales').closest('.grid');
    expect(grid).not.toBeNull();
    expect(grid!.className).toContain('grid-cols-2');
    expect(grid!.className).toContain('lg:grid-cols-3');
    expect(grid!.className).toContain('2xl:grid-cols-6');
    // '2xl:grid-cols-6' itself contains the substring 'xl:grid-cols-6', so
    // check for the OLD class as a distinct, whitespace-bounded token.
    expect(grid!.className.split(/\s+/)).not.toContain('xl:grid-cols-6');
  });

  it('5c. all six summary cards opt into label/value wrapping, none left truncating', async () => {
    setup();
    await screen.findByText('₹9,999.99');

    const labels = ['Total Sales', 'Total Received', 'Total Outstanding', 'Fully Paid', 'Partially Paid'];
    for (const text of labels) {
      const label = screen.getByText(text);
      expect(label.className).toContain('break-words');
      expect(label.className).not.toContain('truncate');
    }
    // 'Unpaid' also matches the filter <option> -- scope to the StatCard's own label node.
    const unpaidLabel = screen.getAllByText('Unpaid').find((el) => el.tagName === 'P');
    expect(unpaidLabel).toBeDefined();
    expect(unpaidLabel!.className).toContain('break-words');

    const values = ['₹9,999.99', '₹8,888.88', '₹1,111.11'];
    for (const text of values) {
      const value = screen.getByText(text);
      expect(value.className).toContain('break-words');
      expect(value.className).not.toContain('truncate');
    }
  });

  it('5d. a large Indian-grouped currency value renders in full, unabbreviated, no ellipsis', async () => {
    apiGet.mockImplementation((url: string) => {
      if (url === '/sales-executives/options') return Promise.resolve(executiveOptions);
      if (url === '/retailers/options') return Promise.resolve(retailerOptions);
      if (url === '/reports/payment-summary') {
        // 1503682.43 -> the exact real formatCurrency() Indian-grouping
        // output this fixture exists to exercise, not a hardcoded string.
        return Promise.resolve({ ...sampleResult(), summary: { ...sampleResult().summary, totalOutstanding: 1503682.43 } });
      }

      return Promise.resolve([]);
    });
    setup();

    const value = await screen.findByText('₹15,03,682.43');
    expect(value).toBeInTheDocument();
    expect(value.className).not.toContain('truncate');
    expect(screen.getByText('Total Outstanding')).toBeInTheDocument();
  });

  it('6. table renders one row per order with its columns', async () => {
    setup();

    expect(await screen.findByText('SO/1')).toBeInTheDocument();
    expect(screen.getByText('SO/2')).toBeInTheDocument();
    expect(screen.getByText('SO/3')).toBeInTheDocument();
    expect(screen.getAllByText('Shop One')).toHaveLength(2);
    // 'Shop Two' also appears as an <option> in the Retailer filter — scope
    // to the table itself, which the DataTable component renders as a
    // real <table> element.
    const table = document.querySelector('table');
    expect(table).not.toBeNull();
    expect(within(table!).getByText('Shop Two')).toBeInTheDocument();
  });

  it('7. payment-status filter sends paymentStatus to the API', async () => {
    setup();
    await screen.findByText('SO/1');

    await userEvent.selectOptions(screen.getByLabelText(/payment status/i), 'PARTIAL');

    await waitFor(() => {
      const lastCall = apiGet.mock.calls.filter((c) => c[0] === '/reports/payment-summary').at(-1);
      expect(lastCall?.[1]).toMatchObject({ paymentStatus: 'PARTIAL' });
    });
  });

  it('8. salesperson filter sends salesExecutiveId to the API', async () => {
    setup();
    await screen.findByText('SO/1');

    await userEvent.selectOptions(screen.getByLabelText(/salesperson/i), 'Amar Patil');

    await waitFor(() => {
      const lastCall = apiGet.mock.calls.filter((c) => c[0] === '/reports/payment-summary').at(-1);
      expect(lastCall?.[1]).toMatchObject({ salesExecutiveId: 'se-amar' });
    });
  });

  it('9. retailer filter sends retailerId to the API', async () => {
    setup();
    await screen.findByText('SO/1');

    await userEvent.selectOptions(screen.getByLabelText(/^retailer$/i), 'Shop Two');

    await waitFor(() => {
      const lastCall = apiGet.mock.calls.filter((c) => c[0] === '/reports/payment-summary').at(-1);
      expect(lastCall?.[1]).toMatchObject({ retailerId: 'r-shop-two' });
    });
  });

  it('10. date filter sends from/to to the API', async () => {
    setup();
    await screen.findByText('SO/1');

    // fireEvent.change, not userEvent.clear+type: a native <input type="date">
    // doesn't accept per-character typing the way a text input does.
    fireEvent.change(screen.getByLabelText(/^from$/i), { target: { value: '2026-01-01' } });

    await waitFor(() => {
      const lastCall = apiGet.mock.calls.filter((c) => c[0] === '/reports/payment-summary').at(-1);
      expect(lastCall?.[1]).toMatchObject({ from: '2026-01-01' });
    });
  });

  it('11. search sends the search term to the API', async () => {
    setup();
    await screen.findByText('SO/1');

    await userEvent.type(screen.getByPlaceholderText(/order number or retailer/i), 'FINDME');

    await waitFor(() => {
      const lastCall = apiGet.mock.calls.filter((c) => c[0] === '/reports/payment-summary').at(-1);
      expect(lastCall?.[1]).toMatchObject({ search: 'FINDME' });
    }, { timeout: 2000 });
  });

  it('12. pagination sends the selected page to the API', async () => {
    apiGet.mockImplementation((url: string) => {
      if (url === '/sales-executives/options') return Promise.resolve(executiveOptions);
      if (url === '/retailers/options') return Promise.resolve(retailerOptions);
      if (url === '/reports/payment-summary') {
        return Promise.resolve({ ...sampleResult(), pagination: { page: 1, perPage: 25, total: 60, totalPages: 3 } });
      }

      return Promise.resolve([]);
    });
    setup();
    await screen.findByText('SO/1');

    await userEvent.click(screen.getByRole('button', { name: /next page/i }));

    await waitFor(() => {
      const lastCall = apiGet.mock.calls.filter((c) => c[0] === '/reports/payment-summary').at(-1);
      // Sent as a string, matching every other paginated report/list page's
      // queryFilters convention in this codebase (e.g. OrderSummaryPage.tsx).
      expect(lastCall?.[1]).toMatchObject({ page: '2' });
    });
  });

  it('13. PAID/PARTIAL/UNPAID render as distinct badges', async () => {
    setup();

    expect(await screen.findByText('UNPAID')).toBeInTheDocument();
    expect(screen.getByText('PARTIAL')).toBeInTheDocument();
    expect(screen.getByText('PAID')).toBeInTheDocument();
  });

  it('14. loading state is shown before data arrives', async () => {
    let resolve!: (value: unknown) => void;
    apiGet.mockImplementation((url: string) => {
      if (url === '/reports/payment-summary') return new Promise((r) => { resolve = r; });

      return Promise.resolve([]);
    });
    setup();

    expect(document.querySelector('.animate-pulse, .animate-spin')).toBeTruthy();
    resolve(emptyResult());
  });

  it('15. empty state is shown when no orders match', async () => {
    apiGet.mockImplementation((url: string) => {
      if (url === '/reports/payment-summary') return Promise.resolve(emptyResult());

      return Promise.resolve([]);
    });
    setup();

    expect(await screen.findByText(/no orders match these filters/i)).toBeInTheDocument();
  });

  it('16. an API error is shown rather than a blank table', async () => {
    apiGet.mockImplementation((url: string) => {
      if (url === '/reports/payment-summary') return Promise.reject(new Error('Cannot reach the server.'));

      return Promise.resolve([]);
    });
    setup();

    expect(await screen.findByText(/cannot reach the server/i)).toBeInTheDocument();
  });

  it('17. settlement statuses: REFUND_DUE / CREDITED filters are sent, rows badge as REFUND DUE / CREDITED, tiles appear only when counted', async () => {
    setup();
    await screen.findByText('SO/1');
    expect(screen.queryByText('Refund Due')).not.toBeInTheDocument(); // zero counts -> no extra tiles (layout unchanged)
    expect(screen.queryByText('Fully Credited')).not.toBeInTheDocument();

    for (const value of ['REFUND_DUE', 'CREDITED']) {
      await userEvent.selectOptions(screen.getByLabelText(/payment status/i), value);
      await waitFor(() => {
        const lastCall = apiGet.mock.calls.filter((c) => c[0] === '/reports/payment-summary').at(-1);
        expect(lastCall?.[1]).toMatchObject({ paymentStatus: value });
      });
    }
  });

  it('18. rows with the new statuses and non-zero counts render their badges and tiles', async () => {
    apiGet.mockImplementation((url: string) => {
      if (url === '/sales-executives/options') return Promise.resolve(executiveOptions);
      if (url === '/retailers/options') return Promise.resolve(retailerOptions);
      if (url === '/reports/payment-summary') {
        const base = sampleResult();
        return Promise.resolve({
          ...base,
          summary: { ...base.summary, refundDueCount: 1, creditedCount: 1 },
          rows: [{ ...base.rows[0], paymentStatus: 'REFUND_DUE' }, { ...base.rows[1], paymentStatus: 'CREDITED' }, base.rows[2]],
        });
      }

      return Promise.resolve([]);
    });
    setup();

    expect(await screen.findByText('REFUND DUE')).toBeInTheDocument();
    expect(screen.getAllByText('CREDITED').length).toBeGreaterThan(0);
    expect(screen.getByText('Refund Due')).toBeInTheDocument();
    expect(screen.getByText('Fully Credited')).toBeInTheDocument();
  });
});
