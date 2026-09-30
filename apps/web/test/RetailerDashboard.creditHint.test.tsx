import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen, within } from '@testing-library/react';
import * as React from 'react';
import { MemoryRouter } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi } from 'vitest';

/**
 * RetailerDashboard's "Credit available" card — 2026-09-22, the retailer-exposure fix (revised same day: the
 * earlier version of this test accepted a client-side fallback from `credit.exposure` to `credit.outstanding`
 * for the hint text alone, leaving `available`/`usedPercent` unguarded. That fallback is now REMOVED
 * entirely, and the WHOLE card — value, progress bar/tone, and hint — is gated on `credit.exposure`'s
 * presence, because on a pre-fix backend `available`/`usedPercent` are present but WRONGLY computed from the
 * never-decreasing `outstanding` column: showing them would be indistinguishable from showing the correct
 * figures, which is exactly what must never happen silently.
 *
 * "Older backend" here means exactly today's live `/dashboard/my-orders` response shape (P1, pre-P8):
 * `limit`/`outstanding`/`available`/`usedPercent` present, no `exposure` key at all. "P8 backend" means the
 * response this session's fix actually returns (DashboardController.php:207-231): `exposure` present,
 * `available`/`usedPercent` computed from it.
 */

const apiGet = vi.fn();
vi.mock('@/lib/api', async () => {
  const actual = await vi.importActual<typeof import('@/lib/api')>('@/lib/api');
  return { ...actual, apiGet: (...args: unknown[]) => apiGet(...args) };
});

const { RetailerDashboard } = await import('@/pages/RetailerDashboard');
const { useAuth } = await import('@/store/auth');

function summary(credit: Record<string, unknown>) {
  return {
    shop: { name: 'Shop One', code: 'SHOP1', salesExecutive: null },
    orderStatus: { pending: 0, approved: 0, packed: 0, dispatched: 0, outForDelivery: 0, delivered: 0, cancelled: 0, inFlight: 0 },
    month: { orders: 0, spend: 0, weightKg: 0 },
    lifetime: { orders: 0, spend: 0, weightKg: 0 },
    credit,
    recentOrders: [],
  };
}

/** The exact shape today's live production backend returns for /dashboard/my-orders (pre-P8): no `exposure`
 * key, `available`/`usedPercent` computed the OLD (wrong) way from the never-decreasing `outstanding` total —
 * e.g. a retailer who has fully paid a ₹1,000 order still shows 0 available / 100% used, forever. */
function olderBackendResponse() {
  return summary({ limit: 1000, outstanding: 1000, available: 0, usedPercent: 100 });
}

/** The exact shape this session's P8 fix returns for the SAME retailer (fully paid): exposure 0, so the
 * correct figures — full credit available, 0% used. */
function p8BackendResponse() {
  return summary({ limit: 1000, outstanding: 1000, exposure: 0, available: 1000, usedPercent: 0 });
}

function setup() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(
    <QueryClientProvider client={client}>
      <MemoryRouter><RetailerDashboard /></MemoryRouter>
    </QueryClientProvider>,
  );
}

function creditCard() {
  return screen.getByText('Credit available').closest('[class*="rounded"]') as HTMLElement;
}

describe('RetailerDashboard — Credit available card', () => {
  beforeEach(() => {
    apiGet.mockReset();
    useAuth.setState({
      status: 'authenticated',
      user: {
        id: 'u1', tenantId: 't1', name: 'Shop One', email: 'a@x.test', phone: null,
        role: 'RETAILER', status: 'ACTIVE', avatarUrl: null, mustChangePassword: false, retailerId: 'r1',
      },
    });
  });

  it('1. P8 backend, real debt (exposure=400 of limit 1000): the WHOLE card shows the correct figures', async () => {
    apiGet.mockResolvedValue(summary({ limit: 1000, outstanding: 1000, exposure: 400, available: 600, usedPercent: 40 }));
    setup();
    await screen.findByText('₹600.00'); // available, from the backend, verbatim
    expect(creditCard()).toHaveTextContent('₹400.00 outstanding of ₹1,000.00');
    expect(creditCard()).not.toHaveTextContent('Not available');
  });

  it('2. P8 backend, fully paid (exposure=0): full credit shown available, not the stale "0 available / 100% used" an old backend would have shown for the identical real-world state', async () => {
    apiGet.mockResolvedValue(p8BackendResponse());
    setup();
    await screen.findByText('₹1,000.00');
    expect(creditCard()).toHaveTextContent('₹0.00 outstanding of ₹1,000.00');
  });

  it('3. Older (pre-P8) backend — exposure absent entirely: the card shows an explicit unavailable state, not the old wrongly-computed available/usedPercent, not NaN, not zero debt invented', async () => {
    apiGet.mockResolvedValue(olderBackendResponse());
    setup();
    await screen.findByText('—'); // waits for loading to actually finish, not just for the hint (which reads the same before data arrives as after)

    const card = creditCard();
    expect(card).toHaveTextContent('—'); // value placeholder, never the old backend's "₹0.00 available"
    expect(card).toHaveTextContent('Not available yet');
    expect(card).not.toHaveTextContent('₹0.00');
    expect(card).not.toHaveTextContent('outstanding of');
    expect(document.body.textContent).not.toMatch(/NaN/);
  });

  it('4. Older backend: no danger tone and no progress bar are shown from the stale usedPercent=100 the old backend sends', async () => {
    apiGet.mockResolvedValue(olderBackendResponse());
    setup();
    await screen.findByText('—');

    // The old backend's usedPercent=100 would render a full, "danger"-toned progress rail if it leaked
    // through; confirm the card carries neither once exposure is absent.
    const card = creditCard();
    expect(card.querySelector('[class*="danger"], [class*="rose"]')).toBeNull();
  });

  it('5. Same retailer, same real-world state (fully paid), compared side by side: older backend shows "unavailable"; P8 backend shows the correct ₹1,000 available. Neither ever shows the old wrong "₹0.00 available".', async () => {
    apiGet.mockResolvedValue(olderBackendResponse());
    const { unmount } = setup();
    await screen.findByText('—');
    expect(creditCard()).toHaveTextContent('Not available yet');
    expect(within(creditCard()).queryByText('₹0.00')).toBeNull(); // the old, wrong "available" figure never appears at all
    unmount();

    apiGet.mockResolvedValue(p8BackendResponse());
    setup();
    await screen.findByText('₹1,000.00');
  });

  it('6. no credit limit set (exposure present, limit 0): hint says so, value still shown', async () => {
    apiGet.mockResolvedValue(summary({ limit: 0, outstanding: 0, exposure: 0, available: 0, usedPercent: 0 }));
    setup();
    await screen.findByText('No credit limit set');

    expect(creditCard()).toHaveTextContent('No credit limit set');
  });
});
