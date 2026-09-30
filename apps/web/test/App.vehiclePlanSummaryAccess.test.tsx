import { render, screen } from '@testing-library/react';
import * as React from 'react';
import { MemoryRouter } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi } from 'vitest';

/**
 * /vehicle-plan-summary route access control — Vehicle Plan Summary release
 * gate. SUPER_ADMIN only, matching every other /vehicle-plans route (see
 * App.vehiclePlansAccess.test.tsx) — Vehicle Planning has never had a
 * SALES_EXECUTIVE/RETAILER/DRIVER-visible surface.
 */

const restoreSession = vi.fn();
vi.mock('@/lib/api', async () => {
  const actual = await vi.importActual<typeof import('@/lib/api')>('@/lib/api');
  return { ...actual, restoreSession: (...args: unknown[]) => restoreSession(...args) };
});

vi.mock('@/components/layout/AppShell', () => ({
  AppShell: ({ children }: { children: React.ReactNode }) => <div data-testid="appshell">{children}</div>,
}));

vi.mock('@/pages/VehiclePlanSummaryPage', () => ({
  VehiclePlanSummaryPage: () => <div>VEHICLE_PLAN_SUMMARY_PAGE</div>,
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

describe('Vehicle Plan Summary — route access control', () => {
  beforeEach(() => {
    restoreSession.mockReset();
    useAuth.setState({ user: null, status: 'loading' });
  });

  it('visible for SUPER_ADMIN', async () => {
    restoreSession.mockResolvedValue({ accessToken: 'tok', user: { ...baseUser, role: 'SUPER_ADMIN' } });

    setup('/vehicle-plan-summary');

    expect(await screen.findByText('VEHICLE_PLAN_SUMMARY_PAGE')).toBeInTheDocument();
  });

  it('hidden/inaccessible for SALES_EXECUTIVE', async () => {
    restoreSession.mockResolvedValue({
      accessToken: 'tok',
      user: { ...baseUser, role: 'SALES_EXECUTIVE', salesExecutiveId: 'se1' },
    });

    setup('/vehicle-plan-summary');

    expect(await screen.findByText(/access denied/i)).toBeInTheDocument();
    expect(screen.queryByText('VEHICLE_PLAN_SUMMARY_PAGE')).not.toBeInTheDocument();
  });

  it('hidden/inaccessible for RETAILER', async () => {
    restoreSession.mockResolvedValue({
      accessToken: 'tok',
      user: { ...baseUser, role: 'RETAILER', retailerId: 'ret1' },
    });

    setup('/vehicle-plan-summary');

    expect(await screen.findByText(/access denied/i)).toBeInTheDocument();
    expect(screen.queryByText('VEHICLE_PLAN_SUMMARY_PAGE')).not.toBeInTheDocument();
  });

  it('hidden/inaccessible for DRIVER', async () => {
    restoreSession.mockResolvedValue({
      accessToken: 'tok',
      user: { ...baseUser, role: 'DRIVER' },
    });

    setup('/vehicle-plan-summary');

    expect(await screen.findByText(/access denied/i)).toBeInTheDocument();
    expect(screen.queryByText('VEHICLE_PLAN_SUMMARY_PAGE')).not.toBeInTheDocument();
  });

  it('a manually typed /vehicle-plan-summary URL cannot bypass the role gate for a Sales Executive', async () => {
    restoreSession.mockResolvedValue({
      accessToken: 'tok',
      user: { ...baseUser, role: 'SALES_EXECUTIVE', salesExecutiveId: 'se1' },
    });

    setup('/vehicle-plan-summary');

    expect(await screen.findByText(/access denied/i)).toBeInTheDocument();
  });
});
