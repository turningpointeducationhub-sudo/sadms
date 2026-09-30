import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, render, screen } from '@testing-library/react';
import * as React from 'react';
import { MemoryRouter } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi } from 'vitest';

/**
 * My Deliveries (Driver Portal) nav-entry visibility — Vehicle Planning
 * Phase 5D. Same shape as AppShell.vehiclePlansNav.test.tsx: nav filtering
 * is a convenience only, the real boundary is the App.tsx route guard
 * (App.driverPortalAccess.test.tsx).
 */

const apiGet = vi.fn();
vi.mock('@/lib/api', async () => {
  const actual = await vi.importActual<typeof import('@/lib/api')>('@/lib/api');
  return { ...actual, apiGet: (...args: unknown[]) => apiGet(...args) };
});

vi.mock('@/hooks/useRealtime', () => ({ useRealtime: () => ({ connected: false }) }));

const { AppShell } = await import('@/components/layout/AppShell');
const { useAuth } = await import('@/store/auth');

function userWithRole(role: string) {
  return {
    id: 'u1', tenantId: 't1', name: 'Test User', email: 'test@sfa.test', phone: null,
    role: role as never, status: 'ACTIVE' as const, avatarUrl: null, mustChangePassword: false,
    salesExecutiveId: role === 'SALES_EXECUTIVE' ? 'se1' : null,
    retailerId: role === 'RETAILER' ? 'ret1' : null,
    driverId: role === 'DRIVER' ? 'drv1' : null,
  };
}

function setup(role: string) {
  act(() => { useAuth.setState({ user: userWithRole(role), status: 'authenticated' }); });
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });

  return render(
    <QueryClientProvider client={client}>
      <MemoryRouter initialEntries={['/']}>
        <AppShell>
          <div>PAGE_CONTENT</div>
        </AppShell>
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

describe('AppShell — My Deliveries nav visibility', () => {
  beforeEach(() => {
    apiGet.mockReset();
    apiGet.mockResolvedValue([]);
  });

  it('1. visible for DRIVER', async () => {
    setup('DRIVER');
    expect(await screen.findByText('My Deliveries')).toBeInTheDocument();
  });

  it('2. hidden for SUPER_ADMIN', async () => {
    setup('SUPER_ADMIN');
    await screen.findByText('PAGE_CONTENT');
    expect(screen.queryByText('My Deliveries')).not.toBeInTheDocument();
  });

  it('3. hidden for SALES_EXECUTIVE', async () => {
    setup('SALES_EXECUTIVE');
    await screen.findByText('PAGE_CONTENT');
    expect(screen.queryByText('My Deliveries')).not.toBeInTheDocument();
  });

  it('4. hidden for RETAILER', async () => {
    setup('RETAILER');
    await screen.findByText('PAGE_CONTENT');
    expect(screen.queryByText('My Deliveries')).not.toBeInTheDocument();
  });

  it('5. DRIVER sees no admin-only nav items (Vehicle Plans, Vehicles, Drivers, Retailers, Products, Orders, Reports)', async () => {
    setup('DRIVER');
    await screen.findByText('My Deliveries');
    for (const label of ['Vehicle Plans', 'Vehicles', 'Drivers', 'Retailers', 'Products', 'Orders', 'Order History', 'Sales Reports', 'Order Summary', 'Payment / Collection Summary']) {
      expect(screen.queryByText(label)).not.toBeInTheDocument();
    }
  });

  it('6. DRIVER does not see the generic Dashboard nav item (My Deliveries is its own landing link)', async () => {
    setup('DRIVER');
    await screen.findByText('My Deliveries');
    expect(screen.queryByText('Dashboard')).not.toBeInTheDocument();
  });
});
