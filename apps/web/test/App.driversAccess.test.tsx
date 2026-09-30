import { render, screen } from '@testing-library/react';
import * as React from 'react';
import { MemoryRouter } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi } from 'vitest';

/**
 * /drivers route access control, and DRIVER role isolation generally
 * (Vehicle Planning Phase 5A).
 *
 * Driver Master is SUPER_ADMIN only, every verb (see DriverController's own
 * docblock) — same shape as Vehicle Master. This is purely the frontend
 * route gate (RequireAuth roles=['SUPER_ADMIN'] in App.tsx); the backend
 * enforces the same restriction independently.
 *
 * Adding DRIVER to UserRole (packages/shared) must not, by itself, grant a
 * DRIVER access to any existing admin screen — every assertion below proves
 * that for the highest-value routes rather than assuming it from the type
 * change alone.
 */

const restoreSession = vi.fn();
vi.mock('@/lib/api', async () => {
  const actual = await vi.importActual<typeof import('@/lib/api')>('@/lib/api');
  return { ...actual, restoreSession: (...args: unknown[]) => restoreSession(...args) };
});

vi.mock('@/components/layout/AppShell', () => ({
  AppShell: ({ children }: { children: React.ReactNode }) => <div data-testid="appshell">{children}</div>,
}));

vi.mock('@/pages/DriversPage', () => ({
  DriversPage: () => <div>DRIVERS_PAGE</div>,
}));

vi.mock('@/pages/VehiclesPage', () => ({
  VehiclesPage: () => <div>VEHICLES_PAGE</div>,
}));

vi.mock('@/pages/VehiclePlansPage', () => ({
  VehiclePlansPage: () => <div>VEHICLE_PLANS_PAGE</div>,
}));

vi.mock('@/pages/RetailersPage', () => ({
  RetailersPage: () => <div>RETAILERS_PAGE</div>,
}));

// Vehicle Planning Phase 5D — the real Driver Dashboard now exists; mocked
// here so this file's "lands safely on /" test doesn't need to mock
// apiGet('/driver/vehicle-plans') as well. DriverDashboardPage.test.tsx
// covers that page's own real behavior in full.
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

describe('Driver Master — route access control', () => {
  beforeEach(() => {
    restoreSession.mockReset();
    useAuth.setState({ user: null, status: 'loading' });
  });

  it('1. accessible for SUPER_ADMIN', async () => {
    restoreSession.mockResolvedValue({ accessToken: 'tok', user: { ...baseUser, role: 'SUPER_ADMIN' } });

    setup('/drivers');

    expect(await screen.findByText('DRIVERS_PAGE')).toBeInTheDocument();
  });

  it('2. hidden for SALES_EXECUTIVE', async () => {
    restoreSession.mockResolvedValue({
      accessToken: 'tok',
      user: { ...baseUser, role: 'SALES_EXECUTIVE', salesExecutiveId: 'se1' },
    });

    setup('/drivers');

    expect(await screen.findByText(/access denied/i)).toBeInTheDocument();
    expect(screen.queryByText('DRIVERS_PAGE')).not.toBeInTheDocument();
  });

  it('3. hidden for RETAILER', async () => {
    restoreSession.mockResolvedValue({
      accessToken: 'tok',
      user: { ...baseUser, role: 'RETAILER', retailerId: 'ret1' },
    });

    setup('/drivers');

    expect(await screen.findByText(/access denied/i)).toBeInTheDocument();
    expect(screen.queryByText('DRIVERS_PAGE')).not.toBeInTheDocument();
  });
});

describe('DRIVER role isolation — a new role must not inherit access to existing admin screens', () => {
  beforeEach(() => {
    restoreSession.mockReset();
    useAuth.setState({ user: null, status: 'loading' });
    restoreSession.mockResolvedValue({
      accessToken: 'tok',
      user: { ...baseUser, role: 'DRIVER', driverId: 'drv1' },
    });
  });

  it('22. DRIVER cannot route to Drivers admin', async () => {
    setup('/drivers');

    expect(await screen.findByText(/access denied/i)).toBeInTheDocument();
    expect(screen.queryByText('DRIVERS_PAGE')).not.toBeInTheDocument();
  });

  it('22b. DRIVER cannot route to Vehicle Master', async () => {
    setup('/vehicles');

    expect(await screen.findByText(/access denied/i)).toBeInTheDocument();
    expect(screen.queryByText('VEHICLES_PAGE')).not.toBeInTheDocument();
  });

  it('21. DRIVER cannot route to Vehicle Plans admin', async () => {
    setup('/vehicle-plans');

    expect(await screen.findByText(/access denied/i)).toBeInTheDocument();
    expect(screen.queryByText('VEHICLE_PLANS_PAGE')).not.toBeInTheDocument();
  });

  it('21b. DRIVER cannot route to Retailers admin', async () => {
    setup('/retailers');

    expect(await screen.findByText(/access denied/i)).toBeInTheDocument();
    expect(screen.queryByText('RETAILERS_PAGE')).not.toBeInTheDocument();
  });

  it('lands safely on "/" without crashing or reaching the staff dashboard — redirected to the real Driver Dashboard (Phase 5D)', async () => {
    setup('/');

    expect(await screen.findByText('DRIVER_DASHBOARD_PAGE')).toBeInTheDocument();
  });
});
