import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import * as React from 'react';
import { MemoryRouter } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi } from 'vitest';

/**
 * Tally Sync page — agent / TallyPrime / sync status, the work list with TallyPrime's messages and the Retry / Skip /
 * "Send anyway" actions, settings with field errors from the API, and the agent token shown exactly once.
 */

const apiGet = vi.fn();
const apiList = vi.fn();
const apiPost = vi.fn();
const apiPatch = vi.fn();

vi.mock('@/lib/api', async () => {
  const actual = await vi.importActual<typeof import('@/lib/api')>('@/lib/api');
  return {
    ...actual,
    apiGet: (...args: unknown[]) => apiGet(...args),
    apiList: (...args: unknown[]) => apiList(...args),
    apiPost: (...args: unknown[]) => apiPost(...args),
    apiPatch: (...args: unknown[]) => apiPatch(...args),
  };
});

vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() } }));

const { TallySyncPage } = await import('@/pages/TallySyncPage');
const { ApiError } = await import('@/lib/api');

const recently = new Date(Date.now() - 20_000).toISOString().slice(0, 19).replace('T', ' ');

const settings = {
  enabled: true, companyName: 'SAMPLE Distributor (Tally)', syncFromDate: '2026-11-01', invoiceMode: 'ITEM', skipCaExported: true,
  syncReceipts: true, syncCreditNotes: true, syncRefunds: true, createMasters: true, itemGstDetails: true,
  salesVoucherType: 'Sales', creditNoteVoucherType: 'Credit Note', receiptVoucherType: 'Receipt', paymentVoucherType: 'Payment',
  partyGroup: 'Sundry Debtors', stockGroup: '', salesLedger: 'Sales', salesReturnLedger: '', cgstLedger: 'CGST', sgstLedger: 'SGST',
  igstLedger: 'IGST', cessLedger: 'Cess', roundOffLedger: 'Round Off', cashLedger: 'Cash', bankLedger: 'Bank', upiLedger: '',
  chequeLedger: '', bankTransferLedger: '',
};

const status = {
  settings,
  counts: { PENDING: 2, IN_FLIGHT: 1, SYNCED: 40, FAILED: 1, SKIPPED: 3 },
  byType: {},
  lastSynced: { label: 'Invoice INV/2026-27/00042', at: recently },
  agents: [{
    id: 'a1', name: 'Office Tally PC', tokenHint: '…9f3c', createdAt: '2026-11-21 10:00:00', revokedAt: null, lastSeenAt: recently, online: true,
    agentVersion: '1.0.0', agentHost: 'OFFICE-PC',
    tally: { reachable: true, banner: 'TallyPrime Server is Running', companies: ['SAMPLE Distributor (Tally)'], error: null },
  }],
};

const failedJob = {
  id: 'j1', type: 'SALES_INVOICE', label: 'Invoice INV/2026-27/00043', tallyName: null, voucherNumber: 'INV/2026-27/00043', documentDate: '2026-11-20',
  amount: '1403.00', status: 'FAILED', statusReason: "Ledger 'Sales GST' does not exist!", errorCode: 'TALLY_ERROR', attempts: 1,
  nextAttemptAt: null, syncedAt: null, tallyResult: 'errors 1',
};
const skippedJob = {
  ...failedJob, id: 'j2', label: 'Invoice INV/2026-27/00040', status: 'SKIPPED', errorCode: 'IN_CA_EXPORT',
  statusReason: 'Already given to the CA in Excel batch B0003 — not sent again, so Tally does not get it twice.',
};
const waitingJob = {
  ...failedJob, id: 'j3', type: 'RECEIPT', label: 'UPI receipt · order SO/2026-27/00043', voucherNumber: 'SADMS/R/00007', status: 'PENDING',
  statusReason: null, errorCode: null, waitingFor: [{ label: 'Invoice INV/2026-27/00043', status: 'FAILED' }],
};

function mockApi(statusData = status, jobs = [failedJob, skippedJob, waitingJob]) {
  apiGet.mockImplementation((url: string) => {
    if (url === '/tally-sync/status') return Promise.resolve(statusData);
    if (url.startsWith('/tally-sync/jobs/')) {
      return Promise.resolve({ ...failedJob, request: '<ENVELOPE><VOUCHER REMOTEID="SADMS-INV-x"/></ENVELOPE>', response: "<RESPONSE><ERRORS>1</ERRORS></RESPONSE>",
        preview: null, previewError: null, dependsOn: [{ id: 'm1', type: 'PARTY', label: 'SAMPLE GANESH TRADERS', status: 'SYNCED' }] });
    }
    return Promise.reject(new Error(`unexpected ${url}`));
  });
  apiList.mockResolvedValue({ data: jobs, meta: { page: 1, perPage: 50, total: jobs.length, totalPages: 1 } });
}

function setup() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });

  return render(
    <QueryClientProvider client={client}>
      <MemoryRouter><TallySyncPage /></MemoryRouter>
    </QueryClientProvider>,
  );
}

describe('Tally Sync page', () => {
  beforeEach(() => {
    apiGet.mockReset();
    apiList.mockReset();
    apiPost.mockReset();
    apiPatch.mockReset();
  });

  it('shows the agent connected, TallyPrime running with the company open, sync on, and the counts', async () => {
    mockApi();
    setup();

    const strip = await screen.findByRole('status');
    expect(within(strip).getByText(/Connected · OFFICE-PC/)).toBeInTheDocument();
    expect(within(strip).getByText(/TallyPrime Server is Running · "SAMPLE Distributor \(Tally\)" open/)).toBeInTheDocument();
    expect(within(strip).getByText(/On · company "SAMPLE Distributor \(Tally\)" · documents from 2026-11-01/)).toBeInTheDocument();
    expect(screen.getByText('Need attention').closest('div')?.parentElement).toHaveTextContent('1');
    expect(screen.getByRole('button', { name: /Retry all that need attention \(1\)/ })).toBeInTheDocument();
  });

  it('warns when TallyPrime is running but the configured company is not open', async () => {
    mockApi({ ...status, agents: [{ ...status.agents[0], tally: { ...status.agents[0].tally, companies: ['Another Co'] } }] });
    setup();

    expect(await screen.findByText(/"SAMPLE Distributor \(Tally\)" is not open \(open: Another Co\)/)).toBeInTheDocument();
  });

  it('lists TallyPrime\'s own message for a refused invoice, what a receipt waits for, and why one was not sent', async () => {
    mockApi();
    setup();

    expect(await screen.findByText("Ledger 'Sales GST' does not exist!")).toBeInTheDocument();
    expect(screen.getByText(/Waiting for: Invoice INV\/2026-27\/00043 \(needs attention\)/)).toBeInTheDocument();
    expect(screen.getByText(/Already given to the CA in Excel batch B0003/)).toBeInTheDocument();
    expect(screen.getByText(/SADMS\/R\/00007/)).toBeInTheDocument();
  });

  it('retries a refused item, asks before sending a skipped one, and asks why before skipping', async () => {
    mockApi();
    apiPost.mockResolvedValue({ ...failedJob, status: 'PENDING' });
    const user = userEvent.setup();
    setup();

    await screen.findByText("Ledger 'Sales GST' does not exist!");
    await user.click(screen.getByRole('button', { name: 'Retry' }));
    await waitFor(() => expect(apiPost).toHaveBeenCalledWith('/tally-sync/jobs/j1/retry', undefined));

    const confirm = vi.spyOn(window, 'confirm').mockReturnValue(false);
    await user.click(screen.getByRole('button', { name: 'Send anyway' }));
    expect(confirm).toHaveBeenCalledWith(expect.stringContaining('Already given to the CA'));
    expect(apiPost).not.toHaveBeenCalledWith('/tally-sync/jobs/j2/retry', undefined);

    vi.spyOn(window, 'prompt').mockReturnValue('Entered in Tally by the CA');
    await user.click(screen.getAllByRole('button', { name: 'Skip' })[0]);
    await waitFor(() => expect(apiPost).toHaveBeenCalledWith('/tally-sync/jobs/j1/skip', { reason: 'Entered in Tally by the CA' }));
  });

  it('opens an item with the XML sent and TallyPrime\'s answer', async () => {
    mockApi();
    const user = userEvent.setup();
    setup();

    await screen.findByText("Ledger 'Sales GST' does not exist!");
    await user.click(screen.getAllByRole('button', { name: 'View' })[0]);
    const panel = await screen.findByLabelText('Item details');
    expect(within(panel).getByText('XML sent to TallyPrime')).toBeInTheDocument();
    expect(within(panel).getByText(/SADMS-INV-x/)).toBeInTheDocument();
    expect(within(panel).getByText(/Party: SAMPLE GANESH TRADERS — In Tally/)).toBeInTheDocument();
  });

  it('saves settings and shows the API\'s field errors next to the fields', async () => {
    mockApi();
    apiPatch.mockRejectedValueOnce(new ApiError({ code: 'VALIDATION_ERROR', message: 'The submitted data is invalid.',
      details: { sgstLedger: ['CGST, SGST, IGST and cess need four different ledgers.'] } }));
    const user = userEvent.setup();
    setup();

    const sgst = await screen.findByLabelText(/SGST ledger/);
    await user.clear(sgst);
    await user.type(sgst, 'CGST');
    await user.click(screen.getByRole('button', { name: 'Save settings' }));
    expect(await screen.findByText('CGST, SGST, IGST and cess need four different ledgers.')).toBeInTheDocument();
    expect(apiPatch).toHaveBeenCalledWith('/tally-sync/settings', expect.objectContaining({ sgstLedger: 'CGST', companyName: 'SAMPLE Distributor (Tally)' }));
  });

  it('shows a new agent token once, inside a ready config.json, and can revoke a token', async () => {
    mockApi();
    const token = `tly_${'0a1b'.repeat(10)}`;
    apiPost.mockImplementation((url: string) => (url === '/tally-sync/agent-tokens'
      ? Promise.resolve({ token, agent: { ...status.agents[0], id: 'a2', name: 'Office Tally PC', tokenHint: '…0a1b' } })
      : Promise.resolve({ ...status.agents[0], revokedAt: recently })));
    const user = userEvent.setup();
    setup();

    await user.click(await screen.findByRole('button', { name: /Create agent token/ }));
    const alert = await screen.findByRole('alert');
    expect(within(alert).getByText(/shown only once/)).toBeInTheDocument();
    expect(alert).toHaveTextContent(`"agentToken": "${token}"`);
    expect(alert).toHaveTextContent('"tallyUrl": "http://localhost:9000"');
    await user.click(within(alert).getByRole('button', { name: 'I have saved it' }));
    expect(screen.queryByText(token, { exact: false })).not.toBeInTheDocument();

    vi.spyOn(window, 'confirm').mockReturnValue(true);
    await user.click(screen.getByRole('button', { name: 'Revoke' }));
    await waitFor(() => expect(apiPost).toHaveBeenCalledWith('/tally-sync/agent-tokens/a1/revoke'));
  });

  it('before any setup: says the agent is not set up and sync is off; "Check for new documents" needs a start date', async () => {
    mockApi({ ...status, settings: { ...settings, enabled: false, syncFromDate: null }, agents: [] }, []);
    setup();

    expect(await screen.findByText(/Not set up yet/)).toBeInTheDocument();
    expect(screen.getByText(/Off — fill in the settings below/)).toBeInTheDocument();
    expect(screen.getByRole('button', { name: /Check for new documents/ })).toBeDisabled();
    expect(await screen.findByText('Nothing here yet.')).toBeInTheDocument();
  });
});
