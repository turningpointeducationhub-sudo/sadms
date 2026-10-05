import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import * as React from 'react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

/** P21 — Admin: business UPI ID + payee name (PATCH /payment-settings). */
const apiGet = vi.fn();
const apiPatch = vi.fn();
vi.mock('@/lib/api', async () => {
  const actual = await vi.importActual<typeof import('@/lib/api')>('@/lib/api');
  return { ...actual, apiGet: (...a: unknown[]) => apiGet(...a), apiPatch: (...a: unknown[]) => apiPatch(...a) };
});
vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() } }));
const { UpiSettingsCard } = await import('@/components/settings/UpiSettingsCard');

function setup() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(<QueryClientProvider client={client}><UpiSettingsCard /></QueryClientProvider>);
}
beforeEach(() => { apiGet.mockReset(); apiPatch.mockReset(); });

describe('UpiSettingsCard', () => {
  it('not configured → says drivers will see "contact Admin"; saving sends both fields', async () => {
    const user = userEvent.setup();
    apiGet.mockResolvedValue({ upiId: null, payeeName: null, configured: false });
    apiPatch.mockResolvedValue({ upiId: 'shop@okbank', payeeName: 'Shop', configured: true });
    setup();
    expect(await screen.findByText(/drivers will see "contact admin"/i)).toBeInTheDocument();
    await user.type(screen.getByLabelText(/business upi id/i), ' shop@okbank ');
    await user.type(screen.getByLabelText(/payee name/i), 'Shop');
    await user.click(screen.getByRole('button', { name: /save upi details/i }));
    await waitFor(() => expect(apiPatch).toHaveBeenCalledWith('/payment-settings', { upiId: 'shop@okbank', payeeName: 'Shop' }));
  });
  it('shows the server validation message', async () => {
    const user = userEvent.setup();
    apiGet.mockResolvedValue({ upiId: null, payeeName: null, configured: false });
    apiPatch.mockRejectedValue(Object.assign(new Error('422'), { isAxiosError: true, response: { status: 422, data: { error: { message: 'Enter a UPI ID like businessname@bankhandle.' } } } }));
    setup();
    await user.type(await screen.findByLabelText(/business upi id/i), 'bad');
    await user.type(screen.getByLabelText(/payee name/i), 'Shop');
    await user.click(screen.getByRole('button', { name: /save upi details/i }));
    expect(await screen.findByRole('alert')).toHaveTextContent(/businessname@bankhandle/i);
  });
  it('configured → Clear sends nulls', async () => {
    const user = userEvent.setup();
    apiGet.mockResolvedValue({ upiId: 'shop@okbank', payeeName: 'Shop', configured: true });
    apiPatch.mockResolvedValue({ upiId: null, payeeName: null, configured: false });
    setup();
    await user.click(await screen.findByRole('button', { name: /^clear$/i }));
    await waitFor(() => expect(apiPatch).toHaveBeenCalledWith('/payment-settings', { upiId: null, payeeName: null }));
  });
});
