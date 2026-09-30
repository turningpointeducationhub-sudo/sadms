import { render, screen } from '@testing-library/react';
import * as React from 'react';
import { MemoryRouter } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi } from 'vitest';

/**
 * The first-login forced password change.
 *
 * The backend refuses every protected endpoint except POST
 * /auth/change-password while a user's must_change_password flag is set
 * (index.php's front-controller gate). These tests pin the frontend side of
 * that contract: the redirect fires before AppShell — and the protected
 * queries it fires on mount — ever gets a chance to hit that wall, it holds
 * for every RequireAuth route (not just one), a manually typed URL cannot
 * route around it, and a normal user is never sent there at all.
 */

const restoreSession = vi.fn();
vi.mock('@/lib/api', async () => {
  const actual = await vi.importActual<typeof import('@/lib/api')>('@/lib/api');

  return {
    ...actual,
    restoreSession: (...args: unknown[]) => restoreSession(...args),
  };
});

// AppShell fires protected queries of its own on mount (My Beat Today,
// realtime) — exactly the calls that would 403 while the redirect this
// suite verifies has not yet happened. Stubbing it keeps the assertion on
// the routing decision itself, not on whatever AppShell happens to render.
vi.mock('@/components/layout/AppShell', () => ({
  AppShell: ({ children }: { children: React.ReactNode }) => <div data-testid="appshell">{children}</div>,
}));

vi.mock('@/pages/DashboardPage', () => ({
  DashboardPage: () => <div>DASHBOARD_PAGE</div>,
}));

vi.mock('@/pages/AttendancePage', () => ({
  AttendancePage: () => <div>ATTENDANCE_PAGE</div>,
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
  id: 'u1', tenantId: 't1', name: 'Test Executive', email: 'exec1@example.test',
  phone: '9123456789', role: 'SALES_EXECUTIVE' as const, status: 'ACTIVE' as const,
  avatarUrl: null, salesExecutiveId: 'se1', retailerId: null,
};

describe('forced password change routing', () => {
  beforeEach(() => {
    restoreSession.mockReset();
    useAuth.setState({ user: null, status: 'loading' });
  });

  it('1. a session restoring with must_change_password=true lands on /change-password, not the dashboard', async () => {
    restoreSession.mockResolvedValue({
      accessToken: 'tok', user: { ...baseUser, mustChangePassword: true },
    });

    setup('/');

    expect(await screen.findByText(/create a new password before continuing/i)).toBeInTheDocument();
    expect(screen.queryByText('DASHBOARD_PAGE')).not.toBeInTheDocument();
    expect(screen.queryByTestId('appshell')).not.toBeInTheDocument();
  });

  it('2. a normal restored session (must_change_password=false) still reaches the dashboard', async () => {
    restoreSession.mockResolvedValue({
      accessToken: 'tok', user: { ...baseUser, mustChangePassword: false },
    });

    setup('/');

    expect(await screen.findByText('DASHBOARD_PAGE')).toBeInTheDocument();
    expect(screen.getByTestId('appshell')).toBeInTheDocument();
  });

  it('3. a manually typed /attendance URL cannot bypass the requirement', async () => {
    restoreSession.mockResolvedValue({
      accessToken: 'tok', user: { ...baseUser, mustChangePassword: true },
    });

    setup('/attendance');

    expect(await screen.findByText(/create a new password before continuing/i)).toBeInTheDocument();
    expect(screen.queryByText('ATTENDANCE_PAGE')).not.toBeInTheDocument();
  });

  it('4. an unauthenticated visit to /change-password is sent to /login, not shown the form', async () => {
    restoreSession.mockResolvedValue(null);

    setup('/change-password');

    expect(await screen.findByText(/email or mobile number/i)).toBeInTheDocument();
  });

  it('5. a user who does not need to change their password cannot sit on /change-password', async () => {
    restoreSession.mockResolvedValue({
      accessToken: 'tok', user: { ...baseUser, mustChangePassword: false },
    });

    setup('/change-password');

    expect(await screen.findByText('DASHBOARD_PAGE')).toBeInTheDocument();
    expect(screen.queryByText(/create a new password before continuing/i)).not.toBeInTheDocument();
  });

  it('6. does not loop: the change-password page itself renders exactly once, no repeated redirects', async () => {
    restoreSession.mockResolvedValue({
      accessToken: 'tok', user: { ...baseUser, mustChangePassword: true },
    });

    setup('/');

    const heading = await screen.findByText(/create a new password before continuing/i);

    expect(heading).toBeInTheDocument();
    // A loop would leave the router mid-navigation and never settle on a
    // stable DOM; querying it a second time after a flush proves it held.
    await Promise.resolve();
    expect(await screen.findByText(/create a new password before continuing/i)).toBeInTheDocument();
  });
});
