import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import * as React from 'react';
import { MemoryRouter } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi } from 'vitest';

/** Driver Master (Vehicle Planning Phase 5A) — DriversPage.tsx. */

const apiList = vi.fn();
const apiPost = vi.fn();
const apiPatch = vi.fn();
const apiDelete = vi.fn();

vi.mock('@/lib/api', async () => {
  const actual = await vi.importActual<typeof import('@/lib/api')>('@/lib/api');

  return {
    ...actual,
    apiList: (...args: unknown[]) => apiList(...args),
    apiPost: (...args: unknown[]) => apiPost(...args),
    apiPatch: (...args: unknown[]) => apiPatch(...args),
    apiDelete: (...args: unknown[]) => apiDelete(...args),
  };
});

vi.mock('sonner', () => ({
  toast: { success: vi.fn(), error: vi.fn() },
}));

const { DriversPage } = await import('@/pages/DriversPage');

function driverRow(overrides: Record<string, unknown> = {}) {
  return {
    id: 'd1', code: 'DRV-001', name: 'Ramesh Kumar', phone: '9876543210', licenseNumber: 'MH12 20230012345',
    notes: null, isActive: true, userId: null, user: null,
    createdAt: '2026-09-01T10:00:00.000Z', updatedAt: '2026-09-01T10:00:00.000Z',
    ...overrides,
  };
}

function listResult(rows: ReturnType<typeof driverRow>[]) {
  return {
    data: rows,
    meta: { page: 1, perPage: 25, total: rows.length, totalPages: 1, hasNext: false, hasPrevious: false },
  };
}

function setup() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });

  return render(
    <QueryClientProvider client={client}>
      <MemoryRouter initialEntries={['/drivers']}>
        <DriversPage />
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

describe('DriversPage', () => {
  beforeEach(() => {
    apiList.mockReset();
    apiPost.mockReset();
    apiPatch.mockReset();
    apiDelete.mockReset();
    apiList.mockResolvedValue(listResult([driverRow()]));
  });

  it('1. page renders', async () => {
    setup();

    expect(await screen.findByText('Driver master')).toBeInTheDocument();
  });

  it('4. list loads', async () => {
    setup();

    expect(await screen.findByText('DRV-001')).toBeInTheDocument();
    expect(screen.getByText('Ramesh Kumar')).toBeInTheDocument();
    expect(screen.getByText('9876543210')).toBeInTheDocument();
  });

  it('5. create form submits code/name/phone', async () => {
    apiPost.mockResolvedValue(driverRow());
    const user = userEvent.setup();
    setup();
    await screen.findByText('DRV-001');

    await user.click(screen.getByRole('button', { name: /new driver/i }));
    await screen.findByLabelText('Code', { exact: false });

    await user.type(screen.getByLabelText('Code', { exact: false }), 'DRV-002');
    await user.type(screen.getByLabelText('Name', { exact: false }), 'Suresh Patil');
    await user.type(screen.getByLabelText('Phone', { exact: false }), '9123456780');
    await user.click(screen.getByRole('button', { name: /create driver/i }));

    expect(apiPost).toHaveBeenCalledWith('/drivers', expect.objectContaining({
      code: 'DRV-002', name: 'Suresh Patil', phone: '9123456780',
    }));
  });

  it('6. edit form pre-fills existing values', async () => {
    const user = userEvent.setup();
    setup();
    await screen.findByText('DRV-001');

    await user.click(screen.getByRole('button', { name: /edit drv-001/i }));

    expect(await screen.findByLabelText('Code', { exact: false })).toHaveValue('DRV-001');
    expect(screen.getByLabelText('Name', { exact: false })).toHaveValue('Ramesh Kumar');
    expect(screen.getByLabelText('Phone', { exact: false })).toHaveValue('9876543210');
  });

  it('6b. edit form hides the login-access section (email/password are create-only)', async () => {
    const user = userEvent.setup();
    setup();
    await screen.findByText('DRV-001');

    await user.click(screen.getByRole('button', { name: /edit drv-001/i }));
    await screen.findByText('Edit DRV-001');

    expect(screen.queryByLabelText(/login email/i)).not.toBeInTheDocument();
    expect(screen.queryByLabelText(/initial password/i)).not.toBeInTheDocument();
  });

  it('7. deactivate (delete) action sends the row\'s id', async () => {
    const user = userEvent.setup();
    apiDelete.mockResolvedValue(undefined);
    setup();
    await screen.findByText('DRV-001');

    await user.click(screen.getByRole('button', { name: /delete drv-001/i }));
    expect(await screen.findByText('Delete driver?')).toBeInTheDocument();

    await user.click(screen.getByRole('button', { name: /^delete$/i }));

    expect(apiDelete).toHaveBeenCalledWith('/drivers/d1', undefined);
  });

  it('8. validation — an invalid phone is rejected client-side before any request', async () => {
    const user = userEvent.setup();
    setup();
    await screen.findByText('DRV-001');

    await user.click(screen.getByRole('button', { name: /new driver/i }));
    await screen.findByLabelText('Code', { exact: false });

    await user.type(screen.getByLabelText('Code', { exact: false }), 'DRV-BAD');
    await user.type(screen.getByLabelText('Name', { exact: false }), 'Bad Phone');
    await user.type(screen.getByLabelText('Phone', { exact: false }), '12345');
    await user.click(screen.getByRole('button', { name: /create driver/i }));

    expect(await screen.findByText(/exactly 10 digits/i)).toBeInTheDocument();
    expect(apiPost).not.toHaveBeenCalled();
  });

  it('9. active/inactive status renders per row', async () => {
    apiList.mockResolvedValue(listResult([
      driverRow({ id: 'd1', code: 'DRV-ACTIVE', isActive: true }),
      driverRow({ id: 'd2', code: 'DRV-OFF', phone: '9000000000', isActive: false }),
    ]));
    setup();
    await screen.findByText('DRV-ACTIVE');

    const table = within(document.querySelector('table')!);
    expect(table.getByText('Active')).toBeInTheDocument();
    expect(table.getByText('Inactive')).toBeInTheDocument();
  });

  it('9b. a driver with login access shows its user status instead of "No login"', async () => {
    apiList.mockResolvedValue(listResult([
      driverRow({
        id: 'd1', code: 'DRV-LOGIN', userId: 'u1',
        user: { id: 'u1', email: 'driver@sfa.test', status: 'ACTIVE', lastLoginAt: null },
      }),
    ]));
    setup();
    await screen.findByText('DRV-LOGIN');

    expect(screen.queryByText('No login')).not.toBeInTheDocument();
  });

  it('10. empty state is shown when no drivers exist', async () => {
    apiList.mockResolvedValue(listResult([]));
    setup();

    expect(await screen.findByText('No drivers found')).toBeInTheDocument();
  });

  it('10b. an API error is shown rather than a blank table', async () => {
    apiList.mockRejectedValue(new Error('Cannot reach the server.'));
    setup();

    expect(await screen.findByText(/cannot reach the server/i)).toBeInTheDocument();
  });

  // ---- Password reset — Phase 5D follow-up ------------------------------

  it('18. Reset Password action is visible for a driver with login access', async () => {
    apiList.mockResolvedValue(listResult([
      driverRow({ id: 'd1', code: 'DRV-LOGIN', userId: 'u1', user: { id: 'u1', email: 'd@sfa.test', status: 'ACTIVE', lastLoginAt: null } }),
    ]));
    setup();
    await screen.findByText('DRV-LOGIN');

    expect(screen.getByRole('button', { name: /reset password for ramesh kumar/i })).toBeInTheDocument();
  });

  it('19. Reset Password action is absent for a profile-only driver (no login access)', async () => {
    apiList.mockResolvedValue(listResult([driverRow({ id: 'd1', userId: null, user: null })]));
    setup();
    await screen.findByText('DRV-001');

    expect(screen.queryByRole('button', { name: /reset password for/i })).toBeNull();
  });

  it('20. a profile-only driver never opens the reset dialog (nothing to click, no crash)', async () => {
    apiList.mockResolvedValue(listResult([driverRow({ id: 'd1', userId: null, user: null })]));
    setup();
    await screen.findByText('DRV-001');

    expect(screen.queryByText('Reset password')).not.toBeInTheDocument();
    expect(apiPost).not.toHaveBeenCalled();
  });

  it('21. validation — the Reset button stays disabled below 10 characters', async () => {
    const user = userEvent.setup();
    apiList.mockResolvedValue(listResult([
      driverRow({ id: 'd1', code: 'DRV-LOGIN', userId: 'u1', user: { id: 'u1', email: 'd@sfa.test', status: 'ACTIVE', lastLoginAt: null } }),
    ]));
    setup();
    await screen.findByText('DRV-LOGIN');

    await user.click(screen.getByRole('button', { name: /reset password for ramesh kumar/i }));
    await screen.findByRole('heading', { name: 'Reset password' });

    const input = screen.getByLabelText(/new password/i);
    await user.type(input, 'short');
    expect(screen.getByRole('button', { name: /^reset password$/i })).toBeDisabled();

    await user.type(input, 'longenough');
    expect(screen.getByRole('button', { name: /^reset password$/i })).toBeEnabled();
  });

  it('22a. a successful reset shows a confirmation toast and closes the dialog', async () => {
    const { toast } = await import('sonner');
    const user = userEvent.setup();
    apiList.mockResolvedValue(listResult([
      driverRow({ id: 'd1', code: 'DRV-LOGIN', userId: 'u1', user: { id: 'u1', email: 'd@sfa.test', status: 'ACTIVE', lastLoginAt: null } }),
    ]));
    apiPost.mockResolvedValue({ message: 'Password reset. They must change it at next sign-in.' });
    setup();
    await screen.findByText('DRV-LOGIN');

    await user.click(screen.getByRole('button', { name: /reset password for ramesh kumar/i }));
    await screen.findByRole('heading', { name: 'Reset password' });
    await user.type(screen.getByLabelText(/new password/i), 'BrandNewPass99');
    await user.click(screen.getByRole('button', { name: /^reset password$/i }));

    expect(apiPost).toHaveBeenCalledWith('/drivers/d1/reset-password', { password: 'BrandNewPass99' });
    await vi.waitFor(() => expect(toast.success).toHaveBeenCalled());
    expect(screen.queryByText('Reset password')).not.toBeInTheDocument();
  });

  it('22b. a failed reset shows an error toast and does not silently succeed', async () => {
    const { toast } = await import('sonner');
    const user = userEvent.setup();
    apiList.mockResolvedValue(listResult([
      driverRow({ id: 'd1', code: 'DRV-LOGIN', userId: 'u1', user: { id: 'u1', email: 'd@sfa.test', status: 'ACTIVE', lastLoginAt: null } }),
    ]));
    apiPost.mockRejectedValue(new Error('This driver has no login account to reset.'));
    setup();
    await screen.findByText('DRV-LOGIN');

    await user.click(screen.getByRole('button', { name: /reset password for ramesh kumar/i }));
    await screen.findByRole('heading', { name: 'Reset password' });
    await user.type(screen.getByLabelText(/new password/i), 'BrandNewPass99');
    await user.click(screen.getByRole('button', { name: /^reset password$/i }));

    await vi.waitFor(() => expect(toast.error).toHaveBeenCalled());
    // The dialog is NOT auto-closed on failure — the admin can see and retry.
    expect(screen.getByRole('heading', { name: 'Reset password' })).toBeInTheDocument();
  });

  it('23. the new password value never lingers in the DOM after a successful reset', async () => {
    const user = userEvent.setup();
    apiList.mockResolvedValue(listResult([
      driverRow({ id: 'd1', code: 'DRV-LOGIN', userId: 'u1', user: { id: 'u1', email: 'd@sfa.test', status: 'ACTIVE', lastLoginAt: null } }),
    ]));
    apiPost.mockResolvedValue({ message: 'Password reset.' });
    setup();
    await screen.findByText('DRV-LOGIN');

    await user.click(screen.getByRole('button', { name: /reset password for ramesh kumar/i }));
    await screen.findByRole('heading', { name: 'Reset password' });
    await user.type(screen.getByLabelText(/new password/i), 'BrandNewPass99');
    await user.click(screen.getByRole('button', { name: /^reset password$/i }));

    await vi.waitFor(() => expect(screen.queryByText('Reset password')).not.toBeInTheDocument());
    expect(screen.queryByDisplayValue('BrandNewPass99')).toBeNull();
    expect(screen.queryByText('BrandNewPass99')).toBeNull();
  });
});
