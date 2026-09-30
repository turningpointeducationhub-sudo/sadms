import { render, screen } from '@testing-library/react';
import * as React from 'react';
import { MemoryRouter } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi } from 'vitest';

/**
 * /order-summary route access control.
 *
 * The Order Summary page is SUPER_ADMIN only in V1 (business requirement:
 * a Sales Executive or Retailer must never even reach it). The backend
 * endpoint it calls (/reports/sales) stays open to all roles unchanged —
 * this is purely the frontend route gate (RequireAuth roles=['SUPER_ADMIN']
 * in App.tsx), mirroring how /sales-executives and /masters/:resource are
 * already admin-gated the same way.
 */

const restoreSession = vi.fn();
vi.mock('@/lib/api', async () => {
  const actual = await vi.importActual<typeof import('@/lib/api')>('@/lib/api');
  return { ...actual, restoreSession: (...args: unknown[]) => restoreSession(...args) };
});

vi.mock('@/components/layout/AppShell', () => ({
  AppShell: ({ children }: { children: React.ReactNode }) => <div data-testid="appshell">{children}</div>,
}));

vi.mock('@/pages/OrderSummaryPage', () => ({
  OrderSummaryPage: () => <div>ORDER_SUMMARY_PAGE</div>,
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

describe('Order Summary — route access control', () => {
  beforeEach(() => {
    restoreSession.mockReset();
    useAuth.setState({ user: null, status: 'loading' });
  });

  it('10. visible for SUPER_ADMIN', async () => {
    restoreSession.mockResolvedValue({ accessToken: 'tok', user: { ...baseUser, role: 'SUPER_ADMIN' } });

    setup('/order-summary');

    expect(await screen.findByText('ORDER_SUMMARY_PAGE')).toBeInTheDocument();
  });

  it('11. hidden/inaccessible for SALES_EXECUTIVE', async () => {
    restoreSession.mockResolvedValue({
      accessToken: 'tok',
      user: { ...baseUser, role: 'SALES_EXECUTIVE', salesExecutiveId: 'se1' },
    });

    setup('/order-summary');

    expect(await screen.findByText(/access denied/i)).toBeInTheDocument();
    expect(screen.queryByText('ORDER_SUMMARY_PAGE')).not.toBeInTheDocument();
  });

  it('12. hidden/inaccessible for RETAILER', async () => {
    restoreSession.mockResolvedValue({
      accessToken: 'tok',
      user: { ...baseUser, role: 'RETAILER', retailerId: 'ret1' },
    });

    setup('/order-summary');

    expect(await screen.findByText(/access denied/i)).toBeInTheDocument();
    expect(screen.queryByText('ORDER_SUMMARY_PAGE')).not.toBeInTheDocument();
  });

  it('a manually typed /order-summary URL cannot bypass the role gate for a Sales Executive', async () => {
    // Same defence-in-depth point changePasswordFlow.test.tsx makes for
    // must_change_password: guessing the URL is not a way around the check.
    restoreSession.mockResolvedValue({
      accessToken: 'tok',
      user: { ...baseUser, role: 'SALES_EXECUTIVE', salesExecutiveId: 'se1' },
    });

    setup('/order-summary');

    expect(await screen.findByText(/access denied/i)).toBeInTheDocument();
  });
});
