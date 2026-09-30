import { render, screen } from '@testing-library/react';
import * as React from 'react';
import { MemoryRouter } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi } from 'vitest';

/**
 * /godowns route access control — Vehicle Planning Phase 5E.
 *
 * Godown Master is SUPER_ADMIN only, every verb (see GodownController's own
 * docblock) — same shape as Driver Master
 * (test/App.driversAccess.test.tsx). This is purely the frontend route gate
 * (RequireAuth roles=['SUPER_ADMIN'] in App.tsx); the backend enforces the
 * same restriction independently.
 */

const restoreSession = vi.fn();
vi.mock('@/lib/api', async () => {
  const actual = await vi.importActual<typeof import('@/lib/api')>('@/lib/api');
  return { ...actual, restoreSession: (...args: unknown[]) => restoreSession(...args) };
});

vi.mock('@/components/layout/AppShell', () => ({
  AppShell: ({ children }: { children: React.ReactNode }) => <div data-testid="appshell">{children}</div>,
}));

vi.mock('@/pages/GodownsPage', () => ({
  GodownsPage: () => <div>GODOWNS_PAGE</div>,
}));

vi.mock('@/pages/DriverDashboardPage', () => ({
  DriverDashboardPage: () => <div>DRIVER_DASHBOARD_PAGE</div>,
}));

const { AppRoutes } = await import('@/App');
const { useAuth } = await import('@/store/auth');

function setup(initialPath: string) {
  return render(
    <MemoryRouter initialEntries={[initialPath]}>
      <AppRoutes />
    </MemoryRouter>,
  );
}

const baseUser = {
  id: 'u1', tenantId: 't1', name: 'Test User', email: 'test@sfa.test', phone: null,
  status: 'ACTIVE' as const, avatarUrl: null, mustChangePassword: false,
  salesExecutiveId: null, retailerId: null, driverId: null,
};

describe('Godown Master — route access control', () => {
  beforeEach(() => {
    restoreSession.mockReset();
    useAuth.setState({ user: null, status: 'loading' });
  });

  it('1. accessible for SUPER_ADMIN', async () => {
    restoreSession.mockResolvedValue({ accessToken: 'tok', user: { ...baseUser, role: 'SUPER_ADMIN' } });

    setup('/godowns');

    expect(await screen.findByText('GODOWNS_PAGE')).toBeInTheDocument();
  });

  it('2. hidden for SALES_EXECUTIVE', async () => {
    restoreSession.mockResolvedValue({
      accessToken: 'tok',
      user: { ...baseUser, role: 'SALES_EXECUTIVE', salesExecutiveId: 'se1' },
    });

    setup('/godowns');

    expect(await screen.findByText(/access denied/i)).toBeInTheDocument();
    expect(screen.queryByText('GODOWNS_PAGE')).not.toBeInTheDocument();
  });

  it('3. hidden for RETAILER', async () => {
    restoreSession.mockResolvedValue({
      accessToken: 'tok',
      user: { ...baseUser, role: 'RETAILER', retailerId: 'ret1' },
    });

    setup('/godowns');

    expect(await screen.findByText(/access denied/i)).toBeInTheDocument();
    expect(screen.queryByText('GODOWNS_PAGE')).not.toBeInTheDocument();
  });

  it('4. hidden for DRIVER', async () => {
    restoreSession.mockResolvedValue({
      accessToken: 'tok',
      user: { ...baseUser, role: 'DRIVER', driverId: 'drv1' },
    });

    setup('/godowns');

    expect(await screen.findByText(/access denied/i)).toBeInTheDocument();
    expect(screen.queryByText('GODOWNS_PAGE')).not.toBeInTheDocument();
  });
});
