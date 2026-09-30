import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import * as React from 'react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

/** Company settings — the seller identity printed on documents. */

const apiGet = vi.fn();
const apiPatch = vi.fn();
vi.mock('@/lib/api', async () => {
  const actual = await vi.importActual<typeof import('@/lib/api')>('@/lib/api');
  return { ...actual, apiGet: (...a: unknown[]) => apiGet(...a), apiPatch: (...a: unknown[]) => apiPatch(...a) };
});
vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() } }));
const { toast } = await import('sonner');
const { CompanySettingsPage } = await import('@/pages/CompanySettingsPage');

function company(overrides: Record<string, unknown> = {}) {
  return {
    id: 't1', name: 'Tenant Trading', legalName: 'Tenant Trading', gstin: null, pan: null, stateCode: '27',
    email: null, phone: null, addressLine1: null, addressLine2: null, city: null, pincode: null, logoUrl: null,
    documentReadiness: { ready: false, missing: ['gstin', 'addressLine1', 'city', 'pincode'] },
    historicalDocumentsProtected: true, pendingLegacySnapshots: { invoices: 0, creditNotes: 0 }, updatedAt: null,
    ...overrides,
  };
}

function setup() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(<QueryClientProvider client={client}><CompanySettingsPage /></QueryClientProvider>);
}

describe('CompanySettingsPage', () => {
  beforeEach(() => {
    apiGet.mockReset(); apiPatch.mockReset(); vi.mocked(toast.success).mockReset(); vi.mocked(toast.error).mockReset();
    apiGet.mockResolvedValue(company());
  });

  it('1. loads the company and never invents legal details (GSTIN/address stay empty)', async () => {
    setup();
    expect(await screen.findByLabelText(/^GSTIN/)).toHaveValue('');
    expect(screen.getByLabelText(/Address line 1/)).toHaveValue('');
    expect(screen.getByLabelText(/Company name/)).toHaveValue('Tenant Trading');
    expect(apiGet).toHaveBeenCalledWith('/company');
  });

  it('2. shows exactly which document fields are missing', async () => {
    setup();
    const banner = await screen.findByText(/Documents are missing seller details/);
    expect(banner.closest('[role=status]')).toHaveTextContent('GSTIN, Address, City, Pincode');
  });

  it('3. hides the missing-details banner once documents are ready', async () => {
    apiGet.mockResolvedValue(company({ documentReadiness: { ready: true, missing: [] } }));
    setup();
    await screen.findByLabelText(/^GSTIN/);
    expect(screen.queryByText(/Documents are missing seller details/)).toBeNull();
  });

  it('4. tells the admin that already-issued documents are frozen and saving only affects future ones', async () => {
    setup();
    expect(await screen.findByText(/An already-issued invoice or credit note reprints exactly as it was issued/)).toBeInTheDocument();
    expect(screen.getByText(/Saving here only affects documents issued from now on/)).toBeInTheDocument();
  });

  it('4b. hides the pending-backfill banner once every document is protected', async () => {
    setup();
    await screen.findByLabelText(/^GSTIN/);
    expect(screen.queryByText(/Saving is not available yet/)).toBeNull();
  });

  it('4c. shows the pending-backfill banner, with counts, when historical documents are not yet protected', async () => {
    apiGet.mockResolvedValue(company({
      historicalDocumentsProtected: false,
      pendingLegacySnapshots: { invoices: 3, creditNotes: 1 },
    }));
    setup();
    const banner = await screen.findByText(/Saving is not available yet/);
    expect(banner.closest('[role=status]')).toHaveTextContent('3 invoice(s) and 1 credit note(s)');
  });

  it('5. Save is disabled until something changes, then sends ONLY the changed fields (trimmed, empty -> null)', async () => {
    const user = userEvent.setup();
    apiPatch.mockResolvedValue(company({ city: 'Pune' }));
    setup();
    const save = await screen.findByRole('button', { name: /save changes/i });
    expect(save).toBeDisabled();
    await user.type(screen.getByLabelText(/^City/), '  Pune ');
    await user.type(screen.getByLabelText(/Address line 2/), '   ');
    expect(save).toBeEnabled();
    await user.click(save);
    expect(apiPatch).toHaveBeenCalledWith('/company', { city: 'Pune', addressLine2: null });
    await waitFor(() => expect(toast.success).toHaveBeenCalled());
  });

  it('6. GSTIN is upper-cased as typed', async () => {
    const user = userEvent.setup();
    setup();
    await user.type(await screen.findByLabelText(/^GSTIN/), '27abcde');
    expect(screen.getByLabelText(/^GSTIN/)).toHaveValue('27ABCDE');
  });

  it('7. changing the state code requires the explicit confirmation before Save enables, and sends the confirm flag', async () => {
    const user = userEvent.setup();
    apiPatch.mockResolvedValue(company({ stateCode: '29' }));
    setup();
    const state = await screen.findByLabelText(/^State code/);
    await user.clear(state);
    await user.type(state, '29');
    const save = screen.getByRole('button', { name: /save changes/i });
    expect(save).toBeDisabled();
    await user.click(screen.getByRole('checkbox'));
    expect(save).toBeEnabled();
    await user.click(save);
    expect(apiPatch).toHaveBeenCalledWith('/company', { stateCode: '29', confirmStateCodeChange: true });
  });

  it('8. a server validation error is shown on its own field and nothing is marked saved', async () => {
    const user = userEvent.setup();
    apiPatch.mockRejectedValue({ isAxiosError: true, response: { data: { error: { message: 'The submitted data is invalid.', details: { gstin: ['That GSTIN is not valid (format or check digit).'] } } } } });
    setup();
    await user.type(await screen.findByLabelText(/^GSTIN/), '27ABCDE1234F1Z9');
    await user.click(screen.getByRole('button', { name: /save changes/i }));
    expect(await screen.findByText(/That GSTIN is not valid/)).toBeInTheDocument();
    expect(toast.success).not.toHaveBeenCalled();
  });

  it('9. Discard reverts unsaved edits', async () => {
    const user = userEvent.setup();
    setup();
    const city = await screen.findByLabelText(/^City/);
    await user.type(city, 'Pune');
    await user.click(screen.getByRole('button', { name: /discard/i }));
    expect(city).toHaveValue('');
    expect(apiPatch).not.toHaveBeenCalled();
  });

  it('10. a load failure shows an error state, not an empty form', async () => {
    apiGet.mockRejectedValue(new Error('boom'));
    setup();
    expect(await screen.findByText(/retry|try again/i)).toBeInTheDocument();
  });
});
