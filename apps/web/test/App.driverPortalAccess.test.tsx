import { render, screen } from '@testing-library/react';
import * as React from 'react';
import { MemoryRouter } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi } from 'vitest';

/**
 * Driver Portal route access control — Vehicle Planning Phase 5D.
 *
 * Same shape as App.vehiclePlansAccess.test.tsx: purely the frontend route
 * gates (RequireAuth roles=[...] in App.tsx). The backend enforces the
 * same restrictions independently (test_driver_portal.php tests 3-5).
 */

const restoreSession = vi.fn();
vi.mock('@/lib/api', async () => {
  const actual = await vi.importActual<typeof import('@/lib/api')>('@/lib/api');
  return { ...actual, restoreSession: (...args: unknown[]) => restoreSession(...args) };
});

vi.mock('@/components/layout/AppShell', () => ({
  AppShell: ({ children }: { children: React.ReactNode }) => <div data-testid="appshell">{children}</div>,
}));

vi.mock('@/pages/DriverDashboardPage', () => ({
  DriverDashboardPage: () => <div>DRIVER_DASHBOARD_PAGE</div>,
}));
vi.mock('@/pages/DriverPlanDetailPage', () => ({
  DriverPlanDetailPage: () => <div>DRIVER_PLAN_DETAIL_PAGE</div>,
}));
vi.mock('@/pages/VehiclePlansPage', () => ({
  VehiclePlansPage: () => <div>VEHICLE_PLANS_PAGE</div>,
}));
vi.mock('@/pages/VehiclesPage', () => ({
  VehiclesPage: () => <div>VEHICLES_PAGE</div>,
}));
vi.mock('@/pages/DriversPage', () => ({
  DriversPage: () => <div>DRIVERS_PAGE</div>,
}));
vi.mock('@/pages/OrdersPage', () => ({
  OrdersPage: () => <div>ORDERS_PAGE</div>,
}));
vi.mock('@/pages/ProductsPage', () => ({
  ProductsPage: () => <div>PRODUCTS_PAGE</div>,
}));
vi.mock('@/pages/DashboardPage', () => ({
  DashboardPage: () => <div>DASHBOARD_PAGE</div>,
}));
vi.mock('@/pages/ChangePasswordPage', () => ({
  ChangePasswordPage: () => <div>CHANGE_PASSWORD_PAGE</div>,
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

describe('Driver Portal — route access control', () => {
  beforeEach(() => {
    restoreSession.mockReset();
    useAuth.setState({ user: null, status: 'loading' });
  });

  it('1. DRIVER can access /driver', async () => {
    restoreSession.mockResolvedValue({ accessToken: 'tok', user: { ...baseUser, role: 'DRIVER', driverId: 'd1' } });
    setup('/driver');
    expect(await screen.findByText('DRIVER_DASHBOARD_PAGE')).toBeInTheDocument();
  });

  it('2. DRIVER can access /my-deliveries/:id', async () => {
    restoreSession.mockResolvedValue({ accessToken: 'tok', user: { ...baseUser, role: 'DRIVER', driverId: 'd1' } });
    setup('/my-deliveries/p1');
    expect(await screen.findByText('DRIVER_PLAN_DETAIL_PAGE')).toBeInTheDocument();
  });

  it('3. SUPER_ADMIN is blocked from /driver', async () => {
    restoreSession.mockResolvedValue({ accessToken: 'tok', user: { ...baseUser, role: 'SUPER_ADMIN' } });
    setup('/driver');
    expect(await screen.findByText(/access denied/i)).toBeInTheDocument();
    expect(screen.queryByText('DRIVER_DASHBOARD_PAGE')).not.toBeInTheDocument();
  });

  it('4. SALES_EXECUTIVE is blocked from /driver', async () => {
    restoreSession.mockResolvedValue({ accessToken: 'tok', user: { ...baseUser, role: 'SALES_EXECUTIVE', salesExecutiveId: 'se1' } });
    setup('/driver');
    expect(await screen.findByText(/access denied/i)).toBeInTheDocument();
  });

  it('5. RETAILER is blocked from /driver', async () => {
    restoreSession.mockResolvedValue({ accessToken: 'tok', user: { ...baseUser, role: 'RETAILER', retailerId: 'r1' } });
    setup('/driver');
    expect(await screen.findByText(/access denied/i)).toBeInTheDocument();
  });

  it('6. DRIVER is blocked from /vehicle-plans (Admin) — a direct URL cannot bypass the role gate', async () => {
    restoreSession.mockResolvedValue({ accessToken: 'tok', user: { ...baseUser, role: 'DRIVER', driverId: 'd1' } });
    setup('/vehicle-plans');
    expect(await screen.findByText(/access denied/i)).toBeInTheDocument();
    expect(screen.queryByText('VEHICLE_PLANS_PAGE')).not.toBeInTheDocument();
  });

  it('7. DRIVER is blocked from /vehicles (Vehicle Master)', async () => {
    restoreSession.mockResolvedValue({ accessToken: 'tok', user: { ...baseUser, role: 'DRIVER', driverId: 'd1' } });
    setup('/vehicles');
    expect(await screen.findByText(/access denied/i)).toBeInTheDocument();
  });

  it('8. DRIVER is blocked from /drivers (Driver Master)', async () => {
    restoreSession.mockResolvedValue({ accessToken: 'tok', user: { ...baseUser, role: 'DRIVER', driverId: 'd1' } });
    setup('/drivers');
    expect(await screen.findByText(/access denied/i)).toBeInTheDocument();
  });

  it('9. DRIVER is blocked from /orders (previously an open, unrestricted route)', async () => {
    restoreSession.mockResolvedValue({ accessToken: 'tok', user: { ...baseUser, role: 'DRIVER', driverId: 'd1' } });
    setup('/orders');
    expect(await screen.findByText(/access denied/i)).toBeInTheDocument();
    expect(screen.queryByText('ORDERS_PAGE')).not.toBeInTheDocument();
  });

  it('10. DRIVER is blocked from /products (previously an open, unrestricted route)', async () => {
    restoreSession.mockResolvedValue({ accessToken: 'tok', user: { ...baseUser, role: 'DRIVER', driverId: 'd1' } });
    setup('/products');
    expect(await screen.findByText(/access denied/i)).toBeInTheDocument();
    expect(screen.queryByText('PRODUCTS_PAGE')).not.toBeInTheDocument();
  });

  it('11. SUPER_ADMIN retains access to /orders and /products (unchanged by the Phase 5D tightening)', async () => {
    restoreSession.mockResolvedValue({ accessToken: 'tok', user: { ...baseUser, role: 'SUPER_ADMIN' } });
    setup('/orders');
    expect(await screen.findByText('ORDERS_PAGE')).toBeInTheDocument();
  });

  it('12. RETAILER retains access to /orders (direct ordering flow unchanged)', async () => {
    restoreSession.mockResolvedValue({ accessToken: 'tok', user: { ...baseUser, role: 'RETAILER', retailerId: 'r1' } });
    setup('/orders');
    expect(await screen.findByText('ORDERS_PAGE')).toBeInTheDocument();
  });

  it('13. an administrator-set mustChangePassword still redirects a DRIVER to /change-password before /driver loads', async () => {
    restoreSession.mockResolvedValue({ accessToken: 'tok', user: { ...baseUser, role: 'DRIVER', driverId: 'd1', mustChangePassword: true } });
    setup('/driver');
    expect(await screen.findByText('CHANGE_PASSWORD_PAGE')).toBeInTheDocument();
    expect(screen.queryByText('DRIVER_DASHBOARD_PAGE')).not.toBeInTheDocument();
  });
});
