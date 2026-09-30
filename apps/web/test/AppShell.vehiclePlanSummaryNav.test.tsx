import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, render, screen } from '@testing-library/react';
import * as React from 'react';
import { MemoryRouter } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi } from 'vitest';

/**
 * Vehicle Plan Summary nav-entry visibility — release gate for the Vehicle
 * Plan Summary report. Same shape as AppShell.vehiclePlansNav.test.tsx:
 * renders the REAL AppShell to confirm the nav item is role-filtered
 * correctly. The route guard in App.vehiclePlanSummaryAccess.test.tsx is the
 * actual security boundary; this only confirms the link itself is hidden.
 */

const apiGet = vi.fn();
vi.mock('@/lib/api', async () => {
  const actual = await vi.importActual<typeof import('@/lib/api')>('@/lib/api');
  return { ...actual, apiGet: (...args: unknown[]) => apiGet(...args) };
});

vi.mock('@/hooks/useRealtime', () => ({ useRealtime: () => ({ connected: false }) }));

const { AppShell } = await import('@/components/layout/AppShell');
const { useAuth } = await import('@/store/auth');

function userForRole(role: string) {
  return {
    id: 'u1', tenantId: 't1', name: 'Test User', email: 'test@sfa.test', phone: null,
    role: role as never, status: 'ACTIVE' as const, avatarUrl: null, mustChangePassword: false,
    salesExecutiveId: role === 'SALES_EXECUTIVE' ? 'se1' : null,
    retailerId: role === 'RETAILER' ? 'ret1' : null,
    driverId: role === 'DRIVER' ? 'd1' : null,
  };
}

function setup(role: string) {
  act(() => { useAuth.setState({ user: userForRole(role), status: 'authenticated' }); });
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

describe('AppShell — Vehicle Plan Summary nav visibility', () => {
  beforeEach(() => {
    apiGet.mockReset();
    apiGet.mockResolvedValue([]);
  });

  it('visible for SUPER_ADMIN', async () => {
    setup('SUPER_ADMIN');
    expect(await screen.findByText('Vehicle Plan Summary')).toBeInTheDocument();
  });

  it('hidden for SALES_EXECUTIVE', async () => {
    setup('SALES_EXECUTIVE');
    await screen.findByText('PAGE_CONTENT');
    expect(screen.queryByText('Vehicle Plan Summary')).not.toBeInTheDocument();
  });

  it('hidden for RETAILER', async () => {
    setup('RETAILER');
    await screen.findByText('PAGE_CONTENT');
    expect(screen.queryByText('Vehicle Plan Summary')).not.toBeInTheDocument();
  });

  it('hidden for DRIVER', async () => {
    setup('DRIVER');
    await screen.findByText('PAGE_CONTENT');
    expect(screen.queryByText('Vehicle Plan Summary')).not.toBeInTheDocument();
  });
});
