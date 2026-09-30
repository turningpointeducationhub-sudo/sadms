import { render, screen } from '@testing-library/react';
import * as React from 'react';
import { MemoryRouter } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi } from 'vitest';

/**
 * /vehicles route access control (Vehicle Planning Phase 1).
 *
 * Vehicle Master is SUPER_ADMIN only in V1 for every verb, including read
 * (see VehicleController's own docblock) — narrower than the Masters
 * convention. This is purely the frontend route gate (RequireAuth
 * roles=['SUPER_ADMIN'] in App.tsx); the backend enforces the same
 * restriction independently (VehicleController tests 21/22). Mirrors
 * App.orderSummaryAccess.test.tsx's exact shape for the same kind of gate.
 */

const restoreSession = vi.fn();
vi.mock('@/lib/api', async () => {
  const actual = await vi.importActual<typeof import('@/lib/api')>('@/lib/api');
  return { ...actual, restoreSession: (...args: unknown[]) => restoreSession(...args) };
});

vi.mock('@/components/layout/AppShell', () => ({
  AppShell: ({ children }: { children: React.ReactNode }) => <div data-testid="appshell">{children}</div>,
}));

vi.mock('@/pages/VehiclesPage', () => ({
  VehiclesPage: () => <div>VEHICLES_PAGE</div>,
}));

vi.mock('@/pages/DashboardPage', () => ({
  DashboardPage: () => <div>DASHBOARD_PAGE</div>,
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
  salesExecutiveId: null, retailerId: null,
};

describe('Vehicle Master — route access control', () => {
  beforeEach(() => {
    restoreSession.mockReset();
    useAuth.setState({ user: null, status: 'loading' });
  });

  it('13. accessible for SUPER_ADMIN', async () => {
    restoreSession.mockResolvedValue({ accessToken: 'tok', user: { ...baseUser, role: 'SUPER_ADMIN' } });

    setup('/vehicles');

    expect(await screen.findByText('VEHICLES_PAGE')).toBeInTheDocument();
  });

  it('14a. no improper role exposure — hidden for SALES_EXECUTIVE', async () => {
    restoreSession.mockResolvedValue({
      accessToken: 'tok',
      user: { ...baseUser, role: 'SALES_EXECUTIVE', salesExecutiveId: 'se1' },
    });

    setup('/vehicles');

    expect(await screen.findByText(/access denied/i)).toBeInTheDocument();
    expect(screen.queryByText('VEHICLES_PAGE')).not.toBeInTheDocument();
  });

  it('14b. no improper role exposure — hidden for RETAILER', async () => {
    restoreSession.mockResolvedValue({
      accessToken: 'tok',
      user: { ...baseUser, role: 'RETAILER', retailerId: 'ret1' },
    });

    setup('/vehicles');

    expect(await screen.findByText(/access denied/i)).toBeInTheDocument();
    expect(screen.queryByText('VEHICLES_PAGE')).not.toBeInTheDocument();
  });

  it('a manually typed /vehicles URL cannot bypass the role gate for a Sales Executive', async () => {
    restoreSession.mockResolvedValue({
      accessToken: 'tok',
      user: { ...baseUser, role: 'SALES_EXECUTIVE', salesExecutiveId: 'se1' },
    });

    setup('/vehicles');

    expect(await screen.findByText(/access denied/i)).toBeInTheDocument();
  });
});
