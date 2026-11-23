import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import * as React from 'react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { useLanguage } from '@/i18n';

/** P35 — Admin: this company's "dispatch only through a vehicle plan" switch (PATCH /vehicle-planning-settings). */
const apiGet = vi.fn();
const apiPatch = vi.fn();
vi.mock('@/lib/api', async () => {
  const actual = await vi.importActual<typeof import('@/lib/api')>('@/lib/api');
  return { ...actual, apiGet: (...a: unknown[]) => apiGet(...a), apiPatch: (...a: unknown[]) => apiPatch(...a) };
});
vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() } }));
const { VehiclePlanningSettingsCard } = await import('@/components/settings/VehiclePlanningSettingsCard');

function setup() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(<QueryClientProvider client={client}><VehiclePlanningSettingsCard /></QueryClientProvider>);
}
beforeEach(() => { apiGet.mockReset(); apiPatch.mockReset(); useLanguage.setState({ lang: 'en' }); });

describe('P35 VehiclePlanningSettingsCard', () => {
  it('S1. off by default; turning on asks for confirmation first, then sends required=true', async () => {
    const user = userEvent.setup();
    apiGet.mockResolvedValue({ required: false, changedAt: null });
    apiPatch.mockResolvedValue({ required: true, changedAt: '2026-10-29 06:00:00.000' });
    setup();
    expect(await screen.findByTestId('vps-state')).toHaveTextContent('Off — the Dispatched button on orders is available');
    await user.click(screen.getByRole('button', { name: 'Turn on' }));
    expect(apiPatch).not.toHaveBeenCalled();
    const dialog = await screen.findByRole('dialog');
    expect(within(dialog).getByText('Require a vehicle plan for every dispatch?')).toBeInTheDocument();
    await user.click(within(dialog).getByRole('button', { name: 'Turn on' }));
    await waitFor(() => expect(apiPatch).toHaveBeenCalledWith('/vehicle-planning-settings', { required: true }));
  });
  it('S2. on: shows the state and the change time; turning off sends required=false', async () => {
    const user = userEvent.setup();
    apiGet.mockResolvedValue({ required: true, changedAt: '2026-10-29 06:00:00.000' });
    apiPatch.mockResolvedValue({ required: false, changedAt: '2026-10-29 07:00:00.000' });
    setup();
    expect(await screen.findByTestId('vps-state')).toHaveTextContent('On — orders leave only through a vehicle plan');
    expect(screen.getByTestId('vps-state')).toHaveTextContent('changed 29 Oct 2026');
    await user.click(screen.getByRole('button', { name: 'Turn off' }));
    await user.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Turn off' }));
    await waitFor(() => expect(apiPatch).toHaveBeenCalledWith('/vehicle-planning-settings', { required: false }));
  });
  it('S3. text follows the interface language (मराठी)', async () => {
    useLanguage.setState({ lang: 'mr' });
    apiGet.mockResolvedValue({ required: false, changedAt: null });
    setup();
    expect(await screen.findByText('डिस्पॅच फक्त वाहन प्लॅनद्वारे')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'चालू करा' })).toBeInTheDocument();
  });
});
