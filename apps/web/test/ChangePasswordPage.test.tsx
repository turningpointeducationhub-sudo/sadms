import { act, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import * as React from 'react';
import { MemoryRouter } from 'react-router-dom';
import { toast } from 'sonner';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const apiPost = vi.fn();
const clearSession = vi.fn();

vi.mock('@/lib/api', async () => {
  const actual = await vi.importActual<typeof import('@/lib/api')>('@/lib/api');

  return {
    ...actual,
    apiPost: (...args: unknown[]) => apiPost(...args),
    clearSession: () => clearSession(),
  };
});

vi.mock('sonner', () => ({
  toast: { success: vi.fn(), error: vi.fn() },
}));

const { ChangePasswordPage } = await import('@/pages/ChangePasswordPage');
const { useAuth } = await import('@/store/auth');
const { ApiError } = await import('@/lib/api');

const user = {
  id: 'u1', tenantId: 't1', name: 'Test Executive', email: 'exec1@example.test',
  phone: '9123456789', role: 'SALES_EXECUTIVE' as const, status: 'ACTIVE' as const,
  avatarUrl: null, mustChangePassword: true, salesExecutiveId: 'se1', retailerId: null,
};

function setup() {
  return render(
    <MemoryRouter initialEntries={['/change-password']}>
      <ChangePasswordPage />
    </MemoryRouter>,
  );
}

describe('ChangePasswordPage', () => {
  beforeEach(() => {
    apiPost.mockReset();
    clearSession.mockReset();
    vi.mocked(toast.success).mockClear();
    act(() => {
      useAuth.setState({ user, status: 'authenticated' });
    });
  });

  it('explains why the page exists', () => {
    setup();

    expect(
      screen.getByText(/administrator created this account with a temporary password/i),
    ).toBeInTheDocument();
  });

  it('6. blocks submit and shows an error when new and confirm do not match, without calling the API', async () => {
    setup();

    await userEvent.type(screen.getByLabelText(/current \(temporary\) password/i), 'TempPass1234');
    await userEvent.type(screen.getByLabelText(/^new password/i), 'BrandNewPassword1');
    await userEvent.type(screen.getByLabelText(/confirm new password/i), 'DifferentPassword1');
    await userEvent.click(screen.getByRole('button', { name: /set password/i }));

    expect(await screen.findByText(/two passwords do not match/i)).toBeInTheDocument();
    expect(apiPost).not.toHaveBeenCalled();
  });

  it('sends currentPassword/newPassword/passwordConfirmation to the existing endpoint', async () => {
    apiPost.mockResolvedValue({ message: 'Your password has been updated. Please sign in again.' });
    setup();

    await userEvent.type(screen.getByLabelText(/current \(temporary\) password/i), 'TempPass1234');
    await userEvent.type(screen.getByLabelText(/^new password/i), 'BrandNewPassword1');
    await userEvent.type(screen.getByLabelText(/confirm new password/i), 'BrandNewPassword1');
    await userEvent.click(screen.getByRole('button', { name: /set password/i }));

    expect(apiPost).toHaveBeenCalledWith('/auth/change-password', {
      currentPassword: 'TempPass1234',
      newPassword: 'BrandNewPassword1',
      passwordConfirmation: 'BrandNewPassword1',
    });
  });

  it('7. on success, ends the local session and sends the user to /login rather than the dashboard', async () => {
    apiPost.mockResolvedValue({ message: 'Your password has been updated. Please sign in again.' });
    setup();

    await userEvent.type(screen.getByLabelText(/current \(temporary\) password/i), 'TempPass1234');
    await userEvent.type(screen.getByLabelText(/^new password/i), 'BrandNewPassword1');
    await userEvent.type(screen.getByLabelText(/confirm new password/i), 'BrandNewPassword1');
    await userEvent.click(screen.getByRole('button', { name: /set password/i }));

    // The backend revokes every refresh token for this user on a password
    // change, including the current session's — so this must not try to
    // keep the tab signed in. This test renders ChangePasswordPage in
    // isolation (no /login route mounted alongside it), so what proves the
    // redirect fired is the page's own content leaving the DOM, plus the
    // session/toast side effects that only run on that success path.
    await waitFor(() => {
      expect(
        screen.queryByText(/administrator created this account with a temporary password/i),
      ).not.toBeInTheDocument();
    });
    expect(clearSession).toHaveBeenCalled();
    expect(useAuth.getState().status).toBe('unauthenticated');
    expect(toast.success).toHaveBeenCalledWith(expect.stringMatching(/sign in with your new password/i));
  });

  it('8. on a wrong current password, stays on the page and shows the backend message', async () => {
    apiPost.mockRejectedValue(
      new ApiError({
        code: 'BUSINESS_RULE_VIOLATION',
        message: 'Your current password is incorrect.',
        details: { currentPassword: ['Your current password is incorrect.'] },
      }),
    );
    setup();

    await userEvent.type(screen.getByLabelText(/current \(temporary\) password/i), 'WrongOldPass1');
    await userEvent.type(screen.getByLabelText(/^new password/i), 'BrandNewPassword1');
    await userEvent.type(screen.getByLabelText(/confirm new password/i), 'BrandNewPassword1');
    await userEvent.click(screen.getByRole('button', { name: /set password/i }));

    // Shown twice by design: the top-level banner and the field-level error
    // under "Current (temporary) password" both surface the same backend text.
    const matches = await screen.findAllByText('Your current password is incorrect.');
    expect(matches.length).toBeGreaterThanOrEqual(1);
    // Still on the change-password form, not bounced anywhere.
    expect(
      screen.getByText(/administrator created this account with a temporary password/i),
    ).toBeInTheDocument();
    expect(clearSession).not.toHaveBeenCalled();
  });

  it('disables submit while the request is in flight', async () => {
    let resolveRequest!: (value: unknown) => void;
    apiPost.mockReturnValue(new Promise((resolve) => { resolveRequest = resolve; }));
    setup();

    await userEvent.type(screen.getByLabelText(/current \(temporary\) password/i), 'TempPass1234');
    await userEvent.type(screen.getByLabelText(/^new password/i), 'BrandNewPassword1');
    await userEvent.type(screen.getByLabelText(/confirm new password/i), 'BrandNewPassword1');
    await userEvent.click(screen.getByRole('button', { name: /set password/i }));

    expect(screen.getByRole('button', { name: /set password/i })).toBeDisabled();
    resolveRequest({ message: 'ok' });
  });

  it('never renders a password value into the DOM other than what the user typed (no prefill)', () => {
    setup();

    expect(screen.getByLabelText(/current \(temporary\) password/i)).toHaveValue('');
    expect(screen.getByLabelText(/^new password/i)).toHaveValue('');
    expect(screen.getByLabelText(/confirm new password/i)).toHaveValue('');
  });

  it('never touches localStorage or sessionStorage — same guarantee as lib/api.ts and store/auth.ts', async () => {
    const fs = await import('node:fs/promises');
    const path = await import('node:path');
    const source = await fs.readFile(
      path.resolve(__dirname, '..', 'src', 'pages', 'ChangePasswordPage.tsx'),
      'utf8',
    );

    expect(source).not.toMatch(/localStorage\.\w/);
    expect(source).not.toMatch(/sessionStorage\.\w/);
  });
});
