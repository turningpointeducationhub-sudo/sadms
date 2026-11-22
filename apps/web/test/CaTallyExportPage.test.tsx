import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import * as React from 'react';
import { MemoryRouter } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi } from 'vitest';

/**
 * CA / Tally Export page — preview of the server-defined columns, validation with invoice numbers,
 * explicit acknowledgement before generating, and the generated / CA-confirmed split in history.
 */

const apiGet = vi.fn();
const apiPost = vi.fn();

vi.mock('@/lib/api', async () => {
  const actual = await vi.importActual<typeof import('@/lib/api')>('@/lib/api');
  return {
    ...actual,
    apiGet: (...args: unknown[]) => apiGet(...args),
    apiPost: (...args: unknown[]) => apiPost(...args),
  };
});

vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() } }));

const { CaTallyExportPage } = await import('@/pages/CaTallyExportPage');
const { ApiError } = await import('@/lib/api');

const HEADERS = ['GSTIN/UIN of Recipient', 'Party Name', 'Add1', 'City', 'Pin_Code', 'Invoice Number', 'Invoice date',
  'Total Invoice Value', 'stock item name', 'Stock Item Gst Rate', 'Qty', 'Unit', 'Item Rate', 'Taxable Value', 'IGST Rate',
  'IGST Amt', 'CGST Rate', 'CGST Amt', 'SGST Rate', 'SGST Amt', 'Rounded off'];
const KEYS = ['gstin', 'party_name', 'add1', 'city', 'pin_code', 'invoice_number', 'invoice_date', 'total_value', 'item_name',
  'item_gst_rate', 'qty', 'unit', 'item_rate', 'taxable_value', 'igst_rate', 'igst_amt', 'cgst_rate', 'cgst_amt', 'sgst_rate', 'sgst_amt', 'rounded_off'];

function preview(overrides: Record<string, unknown> = {}) {
  return {
    profile: {
      version: 'ca-sales-v2;cols=21;inv=first_row',
      sheetName: 'Sales Import',
      invoiceLevelValues: 'FIRST_ROW',
      columns: HEADERS.map((header, i) => ({
        original: [1, 2, 4, 7, 8, 11, 12, 13, 20, 21, 22, 23, 24, 26, 28, 29, 30, 31, 32, 33, 34][i],
        header, key: KEYS[i], type: 'text', letter: String.fromCharCode(65 + i), source: `source of ${header}`,
      })),
      openDecisions: [{ key: 'ca_test_import', title: 'Awaiting the CA\'s test import', detail: 'Defaults until the CA imports a test file.' }],
    },
    summary: {
      invoiceCount: 3, lineCount: 4, excludedCount: 1, errorCount: 1, warningCount: 2, blockedInvoiceCount: 1,
      totals: { totalInvoiceValue: '6576.00', taxable: '5583.75', cgst: '191.50', sgst: '191.50', igst: '609.08', roundOff: '0.17' },
    },
    rows: [Object.fromEntries(KEYS.map((k) => [k, k === 'party_name' ? 'SAMPLE GANESH TRADERS' : k === 'invoice_number' ? 'INV-1' : k === 'item_name' ? 'साखर ५० किलो' : null]))],
    rowsTruncated: false,
    issues: [
      { invoiceId: 'i6', invoiceNumber: 'INV-6', severity: 'error', code: 'LINES_DIFFER_FROM_INVOICE', message: 'Item lines no longer add up to the issued invoice.' },
      { invoiceId: 'i1', invoiceNumber: 'INV-1', severity: 'warning', code: 'LEGACY_NO_BUYER_SNAPSHOT', message: 'Issued before buyer details were frozen at issue.' },
    ],
    excluded: [{ invoiceId: 'i4', invoiceNumber: 'INV-4', code: 'ORDER_CANCELLED', reason: 'The order behind this invoice was cancelled.' }],
    overlaps: [{ invoiceId: 'i1', invoiceNumber: 'INV-1', batchId: 'b1', batchNumber: 1, importStatus: 'GENERATED', generatedAt: '2026-10-04 10:00:00' }],
    notices: [{ key: 'buyer_snapshot', message: 'Invoices issued since buyer snapshots were introduced export the details frozen at issue.' }],
    ...overrides,
  };
}

const batch = {
  id: 'b1', batchNumber: 1, batchLabel: 'B0001', from: '2026-09-01', to: '2026-09-30', retailerName: null,
  invoiceCount: 2, lineCount: 3, totalInvoiceValue: '2583.00', fileName: 'CA_Sales_Export_B0001.xlsx', fileSha256: 'x',
  excluded: [], overlapCount: 0, generatedAt: '2026-10-04 10:00:00', generatedBy: 'Admin', importStatus: 'GENERATED',
  caConfirmedAt: null, caConfirmedBy: null, caConfirmationNote: null,
};

function mockGets(previewData = preview(), history = [batch]) {
  apiGet.mockImplementation((url: string) => {
    if (url === '/ca-export/sales/preview') return Promise.resolve(previewData);
    if (url === '/ca-export/sales/batches') return Promise.resolve(history);
    if (url === '/retailers/options') return Promise.resolve([{ id: 'r1', label: 'SAMPLE GANESH TRADERS' }]);
    return Promise.reject(new Error(`unexpected ${url}`));
  });
}

function setup() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });

  return render(
    <QueryClientProvider client={client}>
      <MemoryRouter><CaTallyExportPage /></MemoryRouter>
    </QueryClientProvider>,
  );
}

describe('CA / Tally Export page', () => {
  beforeEach(() => {
    apiGet.mockReset();
    apiPost.mockReset();
  });

  it('previews exactly the server-defined 21 columns in order (no pcode / P.O. Ddate), with Unicode names', async () => {
    mockGets();
    setup();

    expect(await screen.findByText('Preview — 21 columns')).toBeInTheDocument();
    const headerCells = screen.getAllByRole('columnheader').map((th) => th.textContent ?? '');
    const previewHeaders = headerCells.filter((t) => / · /.test(t)).map((t) => t.split(' · ')[1]);
    expect(previewHeaders).toEqual(HEADERS);
    expect(previewHeaders).not.toContain('pcode');
    expect(previewHeaders).not.toContain('P.O. Ddate');
    expect(screen.getByText(/not yet tested in the CA/)).toBeInTheDocument();
    expect(screen.getByText('साखर ५० किलो', { selector: 'td' })).toBeInTheDocument();
    expect(screen.getByText('SAMPLE GANESH TRADERS', { selector: 'td' })).toBeInTheDocument();
  });

  it('lists validation issues with invoice number and reason, and cancelled invoices as left out', async () => {
    mockGets();
    setup();

    expect(await screen.findByText('Item lines no longer add up to the issued invoice.')).toBeInTheDocument();
    expect(screen.getByText('INV-6')).toBeInTheDocument();
    expect(screen.getByText(/The order behind this invoice was cancelled/)).toBeInTheDocument();
  });

  it('keeps Generate disabled until errors are explicitly left out and the overlap is acknowledged', async () => {
    mockGets();
    apiPost.mockResolvedValue(batch);
    const user = userEvent.setup();
    setup();

    const button = await screen.findByRole('button', { name: /Generate & download Excel/ });
    expect(button).toBeDisabled();

    await user.click(screen.getByLabelText(/Leave them out of this file/));
    expect(button).toBeDisabled();
    await user.click(screen.getByLabelText(/I understand these invoices will be in this file again/));
    expect(button).toBeEnabled();
    expect(button).toHaveTextContent('(2 invoices)');

    global.fetch = vi.fn().mockResolvedValue({ ok: true, blob: () => Promise.resolve(new Blob(['x'])) }) as never;
    URL.createObjectURL = vi.fn(() => 'blob:x');
    URL.revokeObjectURL = vi.fn();
    await user.click(button);

    await waitFor(() => expect(apiPost).toHaveBeenCalledWith('/ca-export/sales/batches',
      expect.objectContaining({ excludeBlocked: true, acknowledgeOverlap: true })));
    await waitFor(() => expect(global.fetch).toHaveBeenCalledWith(expect.stringContaining('/ca-export/sales/batches/b1/download.xlsx'), expect.anything()));
  });

  it('shows "File generated" separately from "CA confirmed imported" and confirms only on explicit action', async () => {
    const confirmed = { ...batch, id: 'b2', batchNumber: 2, batchLabel: 'B0002', importStatus: 'CA_CONFIRMED_IMPORTED', caConfirmedAt: '2026-10-05 09:00:00', caConfirmedBy: 'Admin' };
    mockGets(preview({ overlaps: [], issues: [], summary: { ...preview().summary, blockedInvoiceCount: 0, errorCount: 0 } }), [confirmed, batch]);
    apiPost.mockResolvedValue({ ...batch, importStatus: 'CA_CONFIRMED_IMPORTED' });
    vi.spyOn(window, 'prompt').mockReturnValue('Imported OK');
    const user = userEvent.setup();
    setup();

    const history = (await screen.findByText('B0001')).closest('table') as HTMLElement;
    expect(within(history).getByText('File generated')).toBeInTheDocument();
    expect(within(history).getByText('CA confirmed imported')).toBeInTheDocument();
    // Only the unconfirmed batch offers the action.
    expect(within(history).getAllByRole('button', { name: /Mark CA imported/ })).toHaveLength(1);

    await user.click(within(history).getByRole('button', { name: /Mark CA imported/ }));
    await waitFor(() => expect(apiPost).toHaveBeenCalledWith('/ca-export/sales/batches/b1/confirm-import', { note: 'Imported OK' }));
  });

  it('warns about invoices already in Tally through the Tally agent and needs their own acknowledgement', async () => {
    mockGets(preview({ tallyAgent: [
      { invoiceId: 'i1', invoiceNumber: 'INV-1', state: 'IN_TALLY', at: '2026-10-04 10:00:00' },
      { invoiceId: 'i3', invoiceNumber: 'INV-3', state: 'QUEUED', at: '2026-10-04 09:00:00' },
    ] }));
    apiPost.mockResolvedValue(batch);
    const user = userEvent.setup();
    setup();

    const warning = await screen.findByRole('alert');
    expect(warning).toHaveTextContent('2 invoice(s) are already in Tally through the Tally agent, or queued for it');
    expect(warning).toHaveTextContent(/INV-1 — posted to Tally by the agent on/);
    expect(warning).toHaveTextContent(/INV-3 — queued for the Tally agent, which will post it unless it is skipped/);

    const button = screen.getByRole('button', { name: /Generate & download Excel/ });
    await user.click(screen.getByLabelText(/Leave them out of this file/));
    await user.click(screen.getByLabelText(/I understand these invoices will be in this file again/));
    expect(button).toBeDisabled();
    const agentAck = screen.getByLabelText(/The CA must not import them from it/);
    await user.click(agentAck);
    expect(button).toBeEnabled();

    // A changed selection must be acknowledged again.
    fireEvent.change(screen.getByLabelText('Invoice date from'), { target: { value: '2026-09-02' } });
    await waitFor(() => expect(screen.getByLabelText(/The CA must not import them from it/)).not.toBeChecked());
    await user.click(screen.getByLabelText(/Leave them out of this file/));
    await user.click(screen.getByLabelText(/I understand these invoices will be in this file again/));
    await user.click(screen.getByLabelText(/The CA must not import them from it/));

    global.fetch = vi.fn().mockResolvedValue({ ok: true, blob: () => Promise.resolve(new Blob(['x'])) }) as never;
    URL.createObjectURL = vi.fn(() => 'blob:x');
    URL.revokeObjectURL = vi.fn();
    await user.click(screen.getByRole('button', { name: /Generate & download Excel/ }));
    await waitFor(() => expect(apiPost).toHaveBeenCalledWith('/ca-export/sales/batches',
      expect.objectContaining({ excludeBlocked: true, acknowledgeOverlap: true, acknowledgeTallyAgent: true })));
  });

  it('a backend without the Tally agent shows no agent warning and needs no extra acknowledgement', async () => {
    mockGets(preview({ overlaps: [], issues: [], summary: { ...preview().summary, blockedInvoiceCount: 0, errorCount: 0 } }));
    setup();

    expect(await screen.findByRole('button', { name: /Generate & download Excel/ })).toBeEnabled();
    expect(screen.queryByText(/already in Tally through the Tally agent/)).not.toBeInTheDocument();
  });

  it('if the agent posts an invoice after the preview loaded, a refused generate refreshes the preview so its warning appears', async () => {
    const clean = preview({ overlaps: [], issues: [], summary: { ...preview().summary, blockedInvoiceCount: 0, errorCount: 0 } });
    let current: ReturnType<typeof preview> = clean;
    mockGets();
    apiGet.mockImplementation((url: string) => {
      if (url === '/ca-export/sales/preview') return Promise.resolve(current);
      if (url === '/ca-export/sales/batches') return Promise.resolve([batch]);
      if (url === '/retailers/options') return Promise.resolve([]);
      return Promise.reject(new Error(`unexpected ${url}`));
    });
    apiPost.mockImplementation(() => {
      current = { ...clean, tallyAgent: [{ invoiceId: 'i1', invoiceNumber: 'INV-1', state: 'IN_TALLY', at: '2026-10-04 10:00:00' }] };
      return Promise.reject(new ApiError({ code: 'BUSINESS_RULE_VIOLATION', message: '1 invoice(s) are already in Tally through the Tally agent, or queued for it.',
        details: { acknowledgeTallyAgent: ['1 invoice(s) are already in Tally through the Tally agent, or queued for it.'] } }));
    });
    const user = userEvent.setup();
    setup();

    await user.click(await screen.findByRole('button', { name: /Generate & download Excel/ }));
    expect(await screen.findByText(/1 invoice\(s\) are already in Tally through the Tally agent, or queued for it:/)).toBeInTheDocument();
    expect(screen.getByRole('button', { name: /Generate & download Excel/ })).toBeDisabled();
  });

  it('history notes a batch that included invoices already in Tally via the agent', async () => {
    mockGets(preview(), [{ ...batch, tallyAgentCount: 2 }]);
    setup();

    expect(await screen.findByText('2 invoice(s) already in Tally via the Tally agent')).toBeInTheDocument();
  });
});
