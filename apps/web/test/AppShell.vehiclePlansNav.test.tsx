import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, render, screen } from '@testing-library/react';
import * as React from 'react';
import { MemoryRouter } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi } from 'vitest';

/**
 * Vehicle Plans nav-entry visibility — Vehicle Planning Phase 3.
 *
 * Renders the REAL AppShell (not mocked, unlike App.vehiclePlansAccess.test.
 * tsx's route-guard tests) to confirm the nav item itself is role-filtered
 * correctly. AppShell's own docblock is explicit that this filtering "is a
 * convenience only... hiding a link is never the control" — the route guard
 * in App.vehiclePlansAccess.test.tsx is the actual security boundary this
 * only complements.
 */

const apiGet = vi.fn();
vi.mock('@/lib/api', async () => {
  const actual = await vi.importActual<typeof import('@/lib/api')>('@/lib/api');
  return { ...actual, apiGet: (...args: unknown[]) => apiGet(...args) };
});

// AppShell mounts a real EventSource via useRealtime for its live-connection
// indicator — not available in jsdom, and irrelevant to nav-filtering.
vi.mock('@/hooks/useRealtime', () => ({ useRealtime: () => ({ connected: false }) }));

const { AppShell } = await import('@/components/layout/AppShell');
const { useAuth } = await import('@/store/auth');

function adminOrRole(role: string) {
  return {
    id: 'u1', tenantId: 't1', name: 'Test User', email: 'test@sfa.test', phone: null,
    role: role as never, status: 'ACTIVE' as const, avatarUrl: null, mustChangePassword: false,
    salesExecutiveId: role === 'SALES_EXECUTIVE' ? 'se1' : null,
    retailerId: role === 'RETAILER' ? 'ret1' : null,
  };
}

function setup(role: string) {
  act(() => { useAuth.setState({ user: adminOrRole(role), status: 'authenticated' }); });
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

describe('AppShell — Vehicle Plans nav visibility', () => {
  beforeEach(() => {
    apiGet.mockReset();
    apiGet.mockResolvedValue([]);
  });

  it('39a. visible for SUPER_ADMIN', async () => {
    setup('SUPER_ADMIN');
    expect(await screen.findByText('Vehicle Plans')).toBeInTheDocument();
  });

  it('39b. hidden for SALES_EXECUTIVE', async () => {
    setup('SALES_EXECUTIVE');
    await screen.findByText('PAGE_CONTENT');
    expect(screen.queryByText('Vehicle Plans')).not.toBeInTheDocument();
  });

  it('39c. hidden for RETAILER', async () => {
    setup('RETAILER');
    await screen.findByText('PAGE_CONTENT');
    expect(screen.queryByText('Vehicle Plans')).not.toBeInTheDocument();
  });
});
