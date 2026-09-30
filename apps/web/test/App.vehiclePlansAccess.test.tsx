import { render, screen } from '@testing-library/react';
import * as React from 'react';
import { MemoryRouter } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi } from 'vitest';

/**
 * /vehicle-plans route access control — Vehicle Planning Phase 3.
 *
 * Same shape as App.vehiclesAccess.test.tsx: SUPER_ADMIN only, every verb.
 * The backend enforces the same restriction independently
 * (VehiclePlanController tests 61-64) — this is purely the frontend route
 * gate (RequireAuth roles=['SUPER_ADMIN'] in App.tsx).
 */

const restoreSession = vi.fn();
vi.mock('@/lib/api', async () => {
  const actual = await vi.importActual<typeof import('@/lib/api')>('@/lib/api');
  return { ...actual, restoreSession: (...args: unknown[]) => restoreSession(...args) };
});

vi.mock('@/components/layout/AppShell', () => ({
  AppShell: ({ children }: { children: React.ReactNode }) => <div data-testid="appshell">{children}</div>,
}));

vi.mock('@/pages/VehiclePlansPage', () => ({
  VehiclePlansPage: () => <div>VEHICLE_PLANS_PAGE</div>,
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

describe('Vehicle Plans — route access control', () => {
  beforeEach(() => {
    restoreSession.mockReset();
    useAuth.setState({ user: null, status: 'loading' });
  });

  it('36. SUPER_ADMIN can access /vehicle-plans', async () => {
    restoreSession.mockResolvedValue({ accessToken: 'tok', user: { ...baseUser, role: 'SUPER_ADMIN' } });
    setup('/vehicle-plans');
    expect(await screen.findByText('VEHICLE_PLANS_PAGE')).toBeInTheDocument();
  });

  it('37. SALES_EXECUTIVE is blocked', async () => {
    restoreSession.mockResolvedValue({
      accessToken: 'tok', user: { ...baseUser, role: 'SALES_EXECUTIVE', salesExecutiveId: 'se1' },
    });
    setup('/vehicle-plans');
    expect(await screen.findByText(/access denied/i)).toBeInTheDocument();
    expect(screen.queryByText('VEHICLE_PLANS_PAGE')).not.toBeInTheDocument();
  });

  it('38. RETAILER is blocked', async () => {
    restoreSession.mockResolvedValue({
      accessToken: 'tok', user: { ...baseUser, role: 'RETAILER', retailerId: 'ret1' },
    });
    setup('/vehicle-plans');
    expect(await screen.findByText(/access denied/i)).toBeInTheDocument();
    expect(screen.queryByText('VEHICLE_PLANS_PAGE')).not.toBeInTheDocument();
  });

  it('a manually typed /vehicle-plans URL cannot bypass the role gate for a Sales Executive', async () => {
    restoreSession.mockResolvedValue({
      accessToken: 'tok', user: { ...baseUser, role: 'SALES_EXECUTIVE', salesExecutiveId: 'se1' },
    });
    setup('/vehicle-plans');
    expect(await screen.findByText(/access denied/i)).toBeInTheDocument();
  });
});
