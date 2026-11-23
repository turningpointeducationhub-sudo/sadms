import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import * as React from 'react';
import { MemoryRouter } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi } from 'vitest';

/**
 * Vehicle Plan Summary -> Order Details: Client Report (dynamic product
 * columns, issued invoice numbers) + Detailed Items. Pins the frontend onto
 * GET /reports/vehicle-plan-summary/order-details
 * (VehiclePlanSummaryController::buildOrderDetails()); every figure below is
 * rendered exactly as the server sent it. All data is synthetic.
 */

const apiGet = vi.fn();

vi.mock('@/lib/api', async () => {
  const actual = await vi.importActual<typeof import('@/lib/api')>('@/lib/api');
  return { ...actual, apiGet: (...args: unknown[]) => apiGet(...args) };
});

vi.mock('@/hooks/useOptions', () => ({
  useOptions: () => ({ asSelect: () => [] }),
}));

const { VehiclePlanSummaryPage } = await import('@/pages/VehiclePlanSummaryPage');
const { printSections } = await import('@/components/vehiclePlans/VehiclePlanOrderDetails');

const summary = { from: '2026-09-20', to: '2026-09-20', totals: { plans: 1, orders: 2, stops: 2, quantity: 0, weightKg: 0 }, rows: [] };

const col = (productId: string, name: string, unit: string) => ({ key: `${productId}|${unit}`, productId, name, unit });

const columns = [
  col('p1', 'नारळ पूजा (NARAL POOJA)', 'PCS'),
  col('p4', 'खोबरा (KHOBARA)', 'KG'),
  col('p4', 'खोबरा (KHOBARA)', 'PCS'),
  col('p5', 'खोबरा सळी (KHOBARA SALEE)', 'KG'),
  col('p6', 'साबुदाना (SABUDANA)', 'KG'),
];

const blankCollection = { cash: null, online: null, balance: null, total: null, remark: null };

function orderDetails(overrides: Record<string, unknown> = {}) {
  return {
    from: '2026-09-20', to: '2026-09-20',
    productColumns: columns,
    notes: ['BILL AMT. is the full order value (order total), not an invoice total, and is not prorated for orders split across trips.'],
    plans: [{
      planId: 'p1', planNumber: 'VP/2026-27/00007', planDate: '2026-09-20', status: 'PLANNED',
      vehicleRegistrationNumber: 'MH12AB1234', driverName: 'Test Driver', routeNames: ['Beat Alpha', 'Beat Beta'],
      rows: [
        {
          srNo: 1, orderId: 'o10', orderNumber: 'SO/2026-27/00010', invoiceNumbers: [], salesman: null, shopName: 'Shop Y',
          quantities: { 'p1|PCS': null, 'p4|KG': null, 'p4|PCS': 2, 'p5|KG': null, 'p6|KG': 7 }, billAmount: 800,
          ...blankCollection, tripQuantityDiffersFromOrder: false, splitAcrossTrips: false,
        },
        {
          srNo: 2, orderId: 'o12', orderNumber: 'SO/2026-27/00012', invoiceNumbers: ['INV/2026-27/00101'], salesman: 'Ravi Patil',
          shopName: 'Shree Ganesh Kirana & General Stores, Near Old Bus Stand, Main Market Road (Wholesale)',
          quantities: { 'p1|PCS': 5, 'p4|KG': 1.5, 'p4|PCS': null, 'p5|KG': 2, 'p6|KG': null }, billAmount: 1500.5,
          ...blankCollection, tripQuantityDiffersFromOrder: true, splitAcrossTrips: true,
        },
      ],
      totals: { quantities: { 'p1|PCS': 5, 'p4|KG': 1.5, 'p4|PCS': 2, 'p5|KG': 2, 'p6|KG': 7 }, billAmount: 2300.5 },
      planNotes: ['† Order split across trips: its BILL AMT. is the full order value and also appears on its other trip(s), so the BILL AMT. total is not this trip\'s billed value or collection target.'],
    }],
    items: [{
      planNumber: 'VP/2026-27/00007', planDate: '2026-09-20', planStatus: 'PLANNED', vehicleRegistrationNumber: 'MH12AB1234',
      driverName: 'Test Driver', stopSequence: 1, retailerName: 'Shop Y', retailerCode: 'RET-1', retailerPhone: '9800000000',
      areaAddress: 'Addr', orderNumber: 'SO/2026-27/00010', orderStatus: 'APPROVED', productName: 'Small Coconut', sku: 'SKU-3', unit: 'PCS',
      orderedQuantity: 4, itemWeightKg: 4, orderTotalAmount: 800, plannedTripQuantity: 4, plannedTripWeightKg: 4,
    }],
    ...overrides,
  };
}

function setup(details = orderDetails()) {
  apiGet.mockImplementation((path?: string) => Promise.resolve(String(path).endsWith('/order-details') ? details : summary));
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(
    <QueryClientProvider client={client}>
      <MemoryRouter initialEntries={['/vehicle-plan-summary?from=2026-09-20&to=2026-09-20']}>
        <VehiclePlanSummaryPage />
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

async function clientTable() {
  const sheet = await screen.findByRole('region', { name: 'Client Report VP/2026-27/00007' });
  return { sheet, table: within(sheet).getByRole('table') };
}

describe('Vehicle Plan Summary — Order Details', () => {
  beforeEach(() => apiGet.mockReset());

  it('requests order details with the same filters as the summary', async () => {
    setup();
    await clientTable();
    expect(apiGet).toHaveBeenCalledWith('/reports/vehicle-plan-summary/order-details', { from: '2026-09-20', to: '2026-09-20' });
  });

  it('renders one column per product/unit, in server order, between SHOP NAME and BILL AMT., with RECEIVED grouping', async () => {
    setup();
    const { sheet, table } = await clientTable();
    expect(within(sheet).getByText('20/09/2026')).toBeInTheDocument();
    expect(within(sheet).getByText('Beat Alpha, Beat Beta')).toBeInTheDocument();

    const [top, sub] = within(table).getAllByRole('row').slice(0, 2);
    expect(within(top!).getAllByRole('columnheader').map((th) => th.textContent)).toEqual([
      'SR. NO.', 'SALESMAN', 'INVOICE NO.', 'SHOP NAME',
      'नारळ पूजा (NARAL POOJA)(PCS)', 'खोबरा (KHOBARA)(KG)', 'खोबरा (KHOBARA)(PCS)', 'खोबरा सळी (KHOBARA SALEE)(KG)', 'साबुदाना (SABUDANA)(KG)',
      'BILL AMT.', 'RECEIVED', 'BALANCE', 'TOTAL', 'REMARK',
    ]);
    expect(within(top!).getByText('RECEIVED')).toHaveAttribute('colspan', '2');
    expect(within(sub!).getAllByRole('columnheader').map((th) => th.textContent)).toEqual(['CASH', 'ONLINE']);
  });

  it('shows invoice numbers (Not generated when none), per-unit quantities, blank absent products and collection cells, bold per-column totals', async () => {
    setup();
    const { table } = await clientTable();
    const rows = within(table).getAllByRole('row');
    const cells = (i: number) => within(rows[i]!).getAllByRole('cell').map((td) => td.textContent);

    expect(cells(2)).toEqual(['1', '', 'Not generated', 'Shop Y', '', '', '2', '', '7', '800.00', '', '', '', '', '']);
    expect(cells(3)).toEqual([
      '2', 'Ravi Patil', 'INV/2026-27/00101 †', 'Shree Ganesh Kirana & General Stores, Near Old Bus Stand, Main Market Road (Wholesale)',
      '5', '1.500', '', '2', '', '1,500.50', '', '', '', '', '',
    ]);
    expect(cells(4)).toEqual(['TOTAL', '5', '1.500', '2', '2', '7', '2,300.50', '', '', '', '', '']);
    expect(rows[4]).toHaveClass('vps-total-row');
    expect(within(table).queryByText('SO/2026-27/00010')).not.toBeInTheDocument();
    expect(within(table).queryByRole('textbox')).not.toBeInTheDocument();
  });

  it('shows the notes and the split-order note, and no fixed-mapping warning', async () => {
    setup();
    const { sheet } = await clientTable();
    expect(within(sheet).getByText(/full order value \(order total\), not an invoice total/)).toBeInTheDocument();
    expect(within(sheet).getByText(/not this trip's billed value or collection target/)).toBeInTheDocument();
    expect(within(sheet).getByTitle('Also on another trip — BILL AMT. is the full order value')).toBeInTheDocument();
    expect(screen.queryByText(/not yet linked to catalog products/)).not.toBeInTheDocument();
  });

  it('keeps Detailed Items available with original and planned-trip columns', async () => {
    const user = userEvent.setup();
    setup();
    await clientTable();
    await user.click(screen.getByRole('tab', { name: 'Detailed Items' }));
    expect(screen.getByRole('columnheader', { name: 'Ordered Quantity' })).toBeInTheDocument();
    expect(screen.getByRole('columnheader', { name: 'Planned This Trip Weight (KG)' })).toBeInTheDocument();
    expect(screen.getByText('Small Coconut')).toBeInTheDocument();
    expect(screen.queryByRole('region', { name: /Client Report/ })).not.toBeInTheDocument();
  });

  it('Print renders the sheets into a body-level print root, then removes it', async () => {
    const user = userEvent.setup();
    const print = vi.spyOn(window, 'print').mockImplementation(() => undefined);
    setup();
    await clientTable();
    await user.click(screen.getByRole('button', { name: /Print \/ Save PDF/ }));

    await waitFor(() => expect(print).toHaveBeenCalledTimes(1));
    const root = document.body.querySelector(':scope > .vps-print-root') as HTMLElement;
    expect(root).not.toBeNull();
    // 5 products > 3 → two horizontal sections; jsdom applies the @media screen hide rule, hence hidden: true.
    const tables = within(root).getAllByRole('table', { hidden: true });
    expect(tables).toHaveLength(2);
    const heads = tables.map((t) => within(t).getAllByRole('columnheader', { hidden: true }).map((th) => th.textContent));
    expect(heads[0]!.slice(0, 4)).toEqual(['SR. NO.', 'SALESMAN', 'INVOICE NO.', 'SHOP NAME']);
    expect(heads[0]).toHaveLength(9);
    expect(heads[0]).not.toContain('BILL AMT.');
    expect(heads[1]).toEqual(['SR. NO.', 'SALESMAN', 'INVOICE NO.', 'SHOP NAME', 'BILL AMT.', 'RECEIVED', 'BALANCE', 'TOTAL', 'REMARK', 'CASH', 'ONLINE']);

    window.dispatchEvent(new Event('afterprint'));
    await waitFor(() => expect(document.body.querySelector('.vps-print-root')).toBeNull());
    print.mockRestore();
  });
});

describe('printSections', () => {
  const many = (n: number) => Array.from({ length: n }, (_, i) => col(`p${i}`, `Product ${i}`, 'PCS'));

  it('keeps up to 3 products and the bill/collection columns in one section', () => {
    expect(printSections(many(3))).toEqual([{ columns: many(3), trailing: true, label: null }]);
    expect(printSections([])).toEqual([{ columns: [], trailing: true, label: null }]);
  });

  it('splits wider reports into sections of 9 products, bill/collection last, every product exactly once and in order', () => {
    for (const n of [4, 9, 10, 12, 21, 30]) {
      const sections = printSections(many(n));
      expect(sections.flatMap((s) => s.columns)).toEqual(many(n));
      expect(sections.every((s) => s.columns.length <= 9)).toBe(true);
      expect(sections.filter((s) => s.trailing)).toHaveLength(1);
      expect(sections[sections.length - 1]!.trailing).toBe(true);
      const last = sections[sections.length - 1]!;
      expect(last.columns.length).toBeLessThanOrEqual(3);
      sections.forEach((s, i) => expect(s.label).toMatch(new RegExp(`^Section ${i + 1} of ${sections.length}: `)));
    }
    expect(printSections(many(12)).map((s) => s.columns.length)).toEqual([9, 3]);
    expect(printSections(many(14)).map((s) => s.columns.length)).toEqual([9, 5, 0]);
  });
});
