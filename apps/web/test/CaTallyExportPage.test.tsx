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

// The CA's SALES IMPORT template (profile v5): 44 columns A..AR — 35 named, then 9 unnamed. [header, key, type]
const LAYOUT: [string, string, string][] = [
  ['GSTIN/UIN of Recipient', 'gstin', 'text'], ['Party Name', 'party_name', 'text'], ['pcode', 'pcode', 'blank'], ['Add1', 'add1', 'text'],
  ['Add2', 'add2', 'blank'], ['Add3', 'add3', 'blank'], ['City', 'city', 'text'], ['Pin_Code', 'pin_code', 'code'],
  ['P.O. No.', 'po_no', 'blank'], ['P.O. Ddate', 'po_date', 'blank'],
  ['Invoice Number', 'invoice_number', 'text'], ['Invoice date', 'invoice_date', 'date'], ['Total Invoice Value', 'total_value', 'number'],
  ['Place Of Supply (State)', 'place_of_supply', 'text'], ['GST State Code', 'gst_state_code', 'code'],
  ['Reverse Charge', 'reverse_charge', 'blank'], ['Invoice Type', 'invoice_type', 'blank'], ['E-Commerce GSTIN', 'ecommerce_gstin', 'blank'],
  ['Cess Amount', 'cess_amount', 'number'], ['stock item name', 'item_name', 'text'], ['Stock Item Gst Rate', 'item_gst_rate', 'number'],
  ['Qty', 'qty', 'number'], ['Unit', 'unit', 'text'], ['Item Rate', 'item_rate', 'number'], ['Discount', 'discount', 'number'],
  ['Taxable Value', 'taxable_value', 'number'], ['HSN', 'hsn', 'code'],
  ['IGST Rate', 'igst_rate', 'number'], ['IGST Amt', 'igst_amt', 'number'], ['CGST Rate', 'cgst_rate', 'number'], ['CGST Amt', 'cgst_amt', 'number'],
  ['SGST Rate', 'sgst_rate', 'number'], ['SGST Amt', 'sgst_amt', 'number'], ['Rounded off', 'rounded_off', 'number'], ['HSN DESC', 'hsn_desc', 'blank'],
  ...Array.from({ length: 9 }, (_, i): [string, string, string] => ['', `unnamed_${36 + i}`, 'blank']),
];
const KEYS = LAYOUT.map(([, key]) => key);
const LETTERS = [...'ABCDEFGHIJKLMNOPQRSTUVWXYZ', ...[...'ABCDEFGHIJKLMNOPQR'].map((l) => `A${l}`)];
const ROW: Record<string, string | null> = {
  party_name: 'SAMPLE GANESH TRADERS', invoice_number: 'INV-1', item_name: 'साखर ५० किलो', place_of_supply: 'Maharashtra',
  gst_state_code: '27', hsn: '07139010', igst_amt: '0', rounded_off: '0', cess_amount: '0', invoice_date: '01-Sep-26',
  item_gst_rate: '0', discount: '0',
};

function preview(overrides: Record<string, unknown> = {}) {
  return {
    profile: {
      version: 'ca-sales-v5;cols=44;layout=ca-import;hdr=row1;inv=first_row',
      sheetName: 'Sheet 1',
      invoiceLevelValues: 'FIRST_ROW',
      columns: LAYOUT.map(([header, key, type], i) => ({
        original: i + 1, header, key, type, letter: LETTERS[i], source: `source of ${key}`,
      })),
      openDecisions: [{ key: 'ca_test_import', title: 'Awaiting the CA\'s test import', detail: 'Defaults until the CA imports a test file.' }],
    },
    summary: {
      invoiceCount: 3, lineCount: 4, excludedCount: 1, errorCount: 1, warningCount: 2, blockedInvoiceCount: 1,
      totals: { totalInvoiceValue: '6576.00', taxable: '5583.75', cgst: '191.50', sgst: '191.50', igst: '609.08', roundOff: '0.17' },
    },
    rows: [Object.fromEntries(KEYS.map((k) => [k, ROW[k] ?? null]))],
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

  it('previews the server-defined 44-column SALES IMPORT layout in order, blank columns empty, zeros kept, with Unicode names', async () => {
    mockGets();
    setup();

    expect(await screen.findByText('Preview — 44 columns')).toBeInTheDocument();
    const table = screen.getByText('साखर ५० किलो', { selector: 'td' }).closest('table') as HTMLElement;
    const headerCells = within(table).getAllByRole('columnheader').map((th) => th.textContent ?? '');
    expect(headerCells).toEqual(LAYOUT.map(([header], i) => (header === '' ? LETTERS[i] : `${LETTERS[i]} · ${header}`)));
    expect(headerCells[0]).toBe('A · GSTIN/UIN of Recipient');
    expect(headerCells[34]).toBe('AI · HSN DESC');
    expect(headerCells.slice(35)).toEqual(['AJ', 'AK', 'AL', 'AM', 'AN', 'AO', 'AP', 'AQ', 'AR']); // unnamed: letter only, no invented label
    const cells = within(table).getAllByRole('row')[1].querySelectorAll('td');
    expect(cells).toHaveLength(44);
    LAYOUT.forEach(([, , type], i) => {
      if (type === 'blank') expect(cells[i].textContent).toBe('');
    });
    expect(cells[0].textContent).toBe(''); // no GSTIN: empty, not "-" or "N/A"
    expect(cells[1].textContent).toBe('SAMPLE GANESH TRADERS');
    expect(cells[10].textContent).toBe('INV-1');
    expect([cells[13].textContent, cells[14].textContent]).toEqual(['Maharashtra', '27']);
    expect(cells[19].textContent).toBe('साखर ५० किलो');
    expect(cells[26].textContent).toBe('07139010');
    // genuine zeros shown: cess, GST rate, discount %, IGST amount, round-off
    expect([cells[18].textContent, cells[20].textContent, cells[24].textContent, cells[28].textContent, cells[33].textContent]).toEqual(['0', '0', '0', '0', '0']);
    expect(cells[11].textContent).toBe('01-Sep-26');
    expect(screen.getByText(/not yet tested in the CA/)).toBeInTheDocument();
    expect(screen.getByText(/44 columns A–AR, headers in row 1/)).toBeInTheDocument();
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
