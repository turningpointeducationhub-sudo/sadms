import { render, screen } from '@testing-library/react';
import * as React from 'react';
import { MemoryRouter } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi } from 'vitest';

/**
 * /shop-order-report route access control.
 *
 * SUPER_ADMIN only (P29). The API routes (/reports/shop-orders/*) are SUPER_ADMIN only too and are tested in
 * test_shop_order_report.php; this is the frontend route gate (RequireAuth roles=['SUPER_ADMIN'] in App.tsx).
 */

const restoreSession = vi.fn();
vi.mock('@/lib/api', async () => {
  const actual = await vi.importActual<typeof import('@/lib/api')>('@/lib/api');
  return { ...actual, restoreSession: (...args: unknown[]) => restoreSession(...args) };
});

vi.mock('@/components/layout/AppShell', () => ({
  AppShell: ({ children }: { children: React.ReactNode }) => <div data-testid="appshell">{children}</div>,
}));

vi.mock('@/pages/ShopOrderReportPage', () => ({
  ShopOrderReportPage: () => <div>SHOP_ORDER_REPORT_PAGE</div>,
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

describe('Shop-wise Order Report (P29) — route access control', () => {
  beforeEach(() => {
    restoreSession.mockReset();
    useAuth.setState({ user: null, status: 'loading' });
  });

  it('10. visible for SUPER_ADMIN', async () => {
    restoreSession.mockResolvedValue({ accessToken: 'tok', user: { ...baseUser, role: 'SUPER_ADMIN' } });

    setup('/shop-order-report');

    expect(await screen.findByText('SHOP_ORDER_REPORT_PAGE')).toBeInTheDocument();
  });

  it('11. hidden/inaccessible for SALES_EXECUTIVE', async () => {
    restoreSession.mockResolvedValue({
      accessToken: 'tok',
      user: { ...baseUser, role: 'SALES_EXECUTIVE', salesExecutiveId: 'se1' },
    });

    setup('/shop-order-report');

    expect(await screen.findByText(/access denied/i)).toBeInTheDocument();
    expect(screen.queryByText('SHOP_ORDER_REPORT_PAGE')).not.toBeInTheDocument();
  });

  it('12. hidden/inaccessible for RETAILER', async () => {
    restoreSession.mockResolvedValue({
      accessToken: 'tok',
      user: { ...baseUser, role: 'RETAILER', retailerId: 'ret1' },
    });

    setup('/shop-order-report');

    expect(await screen.findByText(/access denied/i)).toBeInTheDocument();
    expect(screen.queryByText('SHOP_ORDER_REPORT_PAGE')).not.toBeInTheDocument();
  });

  it('a manually typed /shop-order-report URL cannot bypass the role gate for a Sales Executive', async () => {
    // Same defence-in-depth point changePasswordFlow.test.tsx makes for
    // must_change_password: guessing the URL is not a way around the check.
    restoreSession.mockResolvedValue({
      accessToken: 'tok',
      user: { ...baseUser, role: 'SALES_EXECUTIVE', salesExecutiveId: 'se1' },
    });

    setup('/shop-order-report');

    expect(await screen.findByText(/access denied/i)).toBeInTheDocument();
  });
});
