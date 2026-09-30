import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import * as React from 'react';
import { MemoryRouter } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi } from 'vitest';

/**
 * NewOrderPage's "Credit remaining" pre-submit warning — 2026-09-22, the retailer-exposure fix.
 *
 * retailers.outstandingAmount is a lifetime, never-decreasing total of delivered value, not live debt (see
 * RetailerExposure's own docblock). This box used to compute `creditLimit - outstandingAmount` client-side,
 * which is exactly the confirmed defect. That calculation is now removed entirely; the box only renders
 * using the backend-computed `creditExposure` field, and — the specific thing this file exists to prove —
 * on a backend from before this fix (the field simply absent from the response) the box does not render at
 * all: never NaN, never an invented "no debt", never a silent fallback to the removed calculation. The real
 * credit-limit decision always happens server-side in OrderService::create() regardless of what this screen
 * can show.
 */

const apiGet = vi.fn();
const apiList = vi.fn();
const navigate = vi.fn();

vi.mock('@/lib/api', async () => {
  const actual = await vi.importActual<typeof import('@/lib/api')>('@/lib/api');
  return {
    ...actual,
    apiGet: (...args: unknown[]) => apiGet(...args),
    apiList: (...args: unknown[]) => apiList(...args),
  };
});

vi.mock('react-router-dom', async () => {
  const actual = await vi.importActual<typeof import('react-router-dom')>('react-router-dom');
  return { ...actual, useNavigate: () => navigate };
});

const { NewOrderPage } = await import('@/pages/NewOrderPage');
const { useAuth } = await import('@/store/auth');

const RETAILER_OPTION = { id: 'r1', label: 'Shop One', sublabel: 'SHOP1', creditLimit: 1000, outstandingAmount: 600 };

function retailerDetail(overrides: Record<string, unknown> = {}) {
  return {
    id: 'r1', shopName: 'Shop One', ownerName: 'Owner', phone: '9000000000', code: 'SHOP1',
    creditLimit: 1000, outstandingAmount: 600, addresses: [],
    ...overrides,
  };
}

const EMPTY_PRODUCTS = { data: [], meta: { page: 1, perPage: 25, total: 0, totalPages: 1, hasNext: false, hasPrevious: false } };

function setup() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(
    <QueryClientProvider client={client}>
      <MemoryRouter><NewOrderPage /></MemoryRouter>
    </QueryClientProvider>,
  );
}

/** Selects the one retailer and advances to the Product Selection stage, where the credit box lives. */
async function selectRetailerAndAdvance() {
  const user = userEvent.setup();
  await screen.findByLabelText('Search retailers');
  await user.click(await screen.findByRole('button', { name: /Shop One/ }));
  await waitFor(() => expect(screen.getByRole('button', { name: 'Take Order' })).toBeEnabled());
  await user.click(screen.getByRole('button', { name: 'Take Order' }));
}

describe('NewOrderPage — credit remaining warning', () => {
  beforeEach(() => {
    apiGet.mockReset();
    apiList.mockReset();
    useAuth.setState({
      status: 'authenticated',
      user: {
        id: 'u1', tenantId: 't1', name: 'Admin', email: 'a@x.test', phone: null,
        role: 'SUPER_ADMIN', status: 'ACTIVE', avatarUrl: null, mustChangePassword: false,
      },
    });
    apiList.mockResolvedValue(EMPTY_PRODUCTS);
    apiGet.mockImplementation((url: string) => {
      if (url === '/retailers/options') return Promise.resolve([RETAILER_OPTION]);

      return Promise.resolve(retailerDetail());
    });
  });

  it('1. new backend, within the limit: shows the correct remaining amount, no warning', async () => {
    apiGet.mockImplementation((url: string) => {
      if (url === '/retailers/options') return Promise.resolve([RETAILER_OPTION]);

      return Promise.resolve(retailerDetail({ creditLimit: 1000, creditExposure: 600 }));
    });
    setup();
    await selectRetailerAndAdvance();

    expect(await screen.findByText(/Credit remaining:/)).toBeInTheDocument();
    expect(screen.getByText(/Credit remaining:/).parentElement).toHaveTextContent('₹400');
    expect(screen.queryByText(/exceeds the credit limit/)).toBeNull();
  });

  it('2. new backend, exposure exceeds the limit already: shows the warning', async () => {
    apiGet.mockImplementation((url: string) => {
      if (url === '/retailers/options') return Promise.resolve([RETAILER_OPTION]);

      return Promise.resolve(retailerDetail({ creditLimit: 500, creditExposure: 600 }));
    });
    setup();
    await selectRetailerAndAdvance();

    expect(await screen.findByText(/Credit remaining:/)).toBeInTheDocument();
    expect(screen.getByText(/Credit remaining:/).closest('div')).toHaveClass('border-destructive/40');
  });

  it('3. old backend — creditExposure absent from the response: the box does not render at all (never NaN, never a client recomputation)', async () => {
    apiGet.mockImplementation((url: string) => {
      if (url === '/retailers/options') return Promise.resolve([RETAILER_OPTION]);

      // Exactly today's live response shape: creditLimit + outstandingAmount, no creditExposure key.
      return Promise.resolve(retailerDetail({ creditLimit: 1000, outstandingAmount: 600 }));
    });
    setup();
    await selectRetailerAndAdvance();

    await screen.findByRole('heading', { name: 'Order details' });
    expect(screen.queryByText(/Credit remaining:/)).toBeNull();
    expect(screen.queryByText(/NaN/)).toBeNull();
    expect(document.body.textContent).not.toMatch(/NaN/);
  });

  it('4. creditLimit is 0 (no limit set), even with creditExposure present: the box does not render (unchanged zero-limit semantics)', async () => {
    apiGet.mockImplementation((url: string) => {
      if (url === '/retailers/options') return Promise.resolve([RETAILER_OPTION]);

      return Promise.resolve(retailerDetail({ creditLimit: 0, creditExposure: 0 }));
    });
    setup();
    await selectRetailerAndAdvance();

    await screen.findByRole('heading', { name: 'Order details' });
    expect(screen.queryByText(/Credit remaining:/)).toBeNull();
  });
});
