import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import * as React from 'react';
import { MemoryRouter, Route, Routes, useLocation } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

/**
 * P34 — Sales Reports filters: nine separate multi-select filters + period presets are a draft until Apply; Show report by /
 * Chart metric apply at once and keep the applied filters; chips come from the server's answer and remove one value each;
 * Reset returns to the documented defaults; downloads are disabled while changes are unapplied and otherwise send exactly
 * the applied filters; option lists page and search on the server.
 */

const apiGet = vi.fn();
vi.mock('@/lib/api', async () => {
  const actual = await vi.importActual<typeof import('@/lib/api')>('@/lib/api');
  return { ...actual, apiGet: (...args: unknown[]) => apiGet(...args), getAccessToken: () => 'tok' };
});
vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() } }));
// recharts' ResponsiveContainer measures nothing in jsdom; the chart itself is not under test here.
vi.mock('recharts', async () => {
  const actual = await vi.importActual<typeof import('recharts')>('recharts');
  return { ...actual, ResponsiveContainer: ({ children }: { children: React.ReactNode }) => <div style={{ width: 600, height: 300 }}>{children}</div> };
});

const { ReportsPage, presetRange, istToday } = await import('@/pages/ReportsPage');
const i18n = await import('@/i18n');

const id = (n: number) => `e3000000-0000-4000-8000-${String(n).padStart(12, '0')}`;
const PRODUCTS = Array.from({ length: 75 }, (_, i) => ({ id: id(i + 1), label: `Product ${String(i + 1).padStart(2, '0')}`, detail: `SKU-${i + 1}`, status: i === 3 ? 'deleted' : 'active' }));

let lastReportParams: Record<string, unknown> = {};
const reportCalls: Array<Record<string, unknown>> = [];

function reportFor(params: Record<string, unknown>) {
  const productIds = (params.productIds as string[] | undefined) ?? [];
  const sel = (params.salesExecutiveIds as string[] | undefined) ?? [];
  const appliedFilters = [] as unknown[];
  if (productIds.length) appliedFilters.push({ param: 'productIds', type: 'product', label: 'Product',
    values: productIds.map((p) => ({ ...(PRODUCTS.find((x) => x.id === p) ?? { id: p, label: '?', detail: null, status: null }), found: true })) });
  if (sel.length) appliedFilters.push({ param: 'salesExecutiveIds', type: 'salesExecutive', label: 'Salesperson',
    values: sel.map((s) => ({ id: s, label: s === '__unassigned__' ? 'Unassigned' : 'Ravi Kulkarni', detail: 'SE-101', status: 'inactive', found: true })) });
  const period = String(params.period);
  // as the server: two units (KG, PCS) are never added; the chart metric Quantity uses one chosen unit or asks for one.
  // Product 70 is sold only in KG, so that single unit is used automatically.
  const units = productIds.includes(id(70)) ? ['KG'] : ['KG', 'PCS'];
  const unit = params.metric !== 'quantity' ? null : units.length === 1 ? units[0] : units.includes(String(params.unit)) ? String(params.unit) : null;
  const byUnit = [{ unitCode: 'KG', quantity: 10 }, { unitCode: 'PCS', quantity: 3 }].filter((u) => units.includes(u.unitCode));
  const inUnit = (u: string | null) => (u === 'KG' ? 10 : u === 'PCS' ? 3 : null);
  const [from, to] = period === 'custom' ? [String(params.from), String(params.to)] : presetRange(period as 'thisMonth', istToday());

  return {
    dimension: params.dimension, dimensionLabel: 'X', metric: params.metric, period, from, to,
    quantityUnit: unit, quantityUnits: units, quantityUnitRequired: params.metric === 'quantity' && !unit,
    appliedFilters, revenueBasis: productIds.length ? 'matchingLines' : 'orderTotal',
    rows: [{ key: 'r1', name: 'Anand Kirana', detail: 'ANK-001', status: 'active', periodStart: null, periodEnd: null, orders: 2, quantity: inUnit(unit),
      quantityByUnitCode: byUnit, weightKg: 10.3, volumeLtr: 0, revenue: 853, taxable: 800, tax: 53, sharePercent: 100 }],
    chart: params.metric === 'quantity' ? (unit ? [{ key: 'r1', name: 'Anand Kirana', value: inUnit(unit) }] : [])
      : [{ key: 'r1', name: 'Anand Kirana', value: 853 }],
    totals: { orders: 2, quantity: inUnit(unit), quantityByUnitCode: byUnit,
      weightKg: 10.3, volumeLtr: 0, revenue: 853, taxable: 800, tax: 53, roundOffExcluded: productIds.length ? -0.4 : 0 },
    pagination: { page: 1, perPage: 50, totalGroups: 1, totalPages: 1 }, generatedAt: '2026-10-27 10:00:00',
  };
}

function api(url: string, params: Record<string, unknown> = {}) {
  if (url === '/reports/sales-report') {
    lastReportParams = params;
    reportCalls.push(params);
    return Promise.resolve(reportFor(params));
  }
  if (url === '/reports/sales-report/options') {
    const q = String(params.search ?? '').toLowerCase();
    const list = params.type === 'product' ? PRODUCTS : params.type === 'salesExecutive'
      ? [{ id: '__unassigned__', label: 'Unassigned', detail: null, status: null }, { id: 'se1', label: 'Ravi Kulkarni', detail: 'SE-101', status: 'inactive' }] : [];
    const hits = list.filter((o) => !q || `${o.label} ${o.detail}`.toLowerCase().includes(q));
    const page = Number(params.page); const perPage = Number(params.perPage);
    return Promise.resolve({ items: hits.slice((page - 1) * perPage, page * perPage), total: hits.length, page, perPage, totalPages: Math.max(1, Math.ceil(hits.length / perPage)) });
  }
  return Promise.reject(new Error(`unexpected ${url}`));
}

let location = '';
function LocationProbe() {
  const l = useLocation();
  location = l.search;
  return null;
}

function setup(path = '/reports') {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(
    <QueryClientProvider client={client}>
      <MemoryRouter initialEntries={[path]}>
        <Routes><Route path="/reports" element={<><ReportsPage /><LocationProbe /></>} /></Routes>
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

async function pick(fieldLabel: RegExp, optionText: string) {
  fireEvent.click(screen.getByRole('button', { name: fieldLabel }));
  const list = await screen.findByRole('listbox', { name: fieldLabel });
  fireEvent.click(await within(list).findByText(optionText));
}

beforeEach(() => {
  apiGet.mockReset();
  apiGet.mockImplementation(api);
  reportCalls.length = 0;
  act(() => i18n.useLanguage.setState({ lang: 'en', explicit: false }));
});
afterEach(() => { vi.unstubAllGlobals(); });

describe('Sales Reports filters', () => {
  it('F1. opens on the documented defaults: This month, Retailer wise, Revenue, no filters', async () => {
    setup();
    await waitFor(() => expect(reportCalls.length).toBeGreaterThan(0));
    expect(lastReportParams).toMatchObject({ dimension: 'retailer', metric: 'revenue', period: 'thisMonth', page: 1, perPage: 50 });
    expect(lastReportParams).not.toHaveProperty('from');
    expect(await screen.findByText('None — all sales')).toBeInTheDocument();
    expect(screen.getByLabelText('Period')).toHaveValue('thisMonth');
    expect(screen.getByLabelText('From')).toBeDisabled();
  });

  it('F2. a product works alone; choosing it changes nothing until Apply; downloads are disabled meanwhile', async () => {
    setup();
    await screen.findByText('Anand Kirana', { selector: 'span' });
    const before = reportCalls.length;
    await pick(/^Product/, 'Product 02');
    expect(screen.getAllByText(/Filters changed but not applied yet/)[0]).toBeInTheDocument();
    expect(screen.getByRole('button', { name: /CSV/ })).toBeDisabled();
    expect(screen.getByRole('button', { name: /Excel/ })).toBeDisabled();
    expect(reportCalls.length).toBe(before);
    expect(screen.getByText('None — all sales')).toBeInTheDocument();   // labels still describe the figures shown

    fireEvent.click(screen.getByRole('button', { name: 'Apply filters' }));
    await waitFor(() => expect(lastReportParams.productIds).toEqual([id(2)]));
    expect(await screen.findByText('Product: Product 02')).toBeInTheDocument();
    expect(screen.queryByText(/Filters changed but not applied yet/)).not.toBeInTheDocument();
    expect(screen.getByRole('button', { name: /CSV/ })).toBeEnabled();
    expect(screen.getByText(/revenue counts only the matching order lines/)).toBeInTheDocument();
    expect(screen.getByText(/round-off of -₹0.40 is not included/)).toBeInTheDocument();
  });

  it('F3. several values in one filter are sent together; another filter combines with them', async () => {
    setup();
    await screen.findByText('Anand Kirana', { selector: 'span' });
    await pick(/^Product/, 'Product 01');
    fireEvent.click(await screen.findByText('Product 03'));
    expect(screen.getByRole('button', { name: /^Product/ })).toHaveTextContent('2 selected');
    await pick(/^Salesperson/, 'Ravi Kulkarni');
    fireEvent.click(screen.getByRole('button', { name: 'Apply filters' }));
    await waitFor(() => expect(lastReportParams).toMatchObject({ productIds: [id(1), id(3)], salesExecutiveIds: ['se1'] }));
    expect(await screen.findByText('Salesperson: Ravi Kulkarni')).toBeInTheDocument();
    expect(screen.getAllByText('Inactive').length).toBeGreaterThan(0);
  });

  it('F4. Show report by and Chart metric apply at once and keep the applied filters; an unapplied draft stays unapplied', async () => {
    setup(`/reports?productIds=${id(5)}`);
    await screen.findByText('Product: Product 05');
    await pick(/^Salesperson/, 'Ravi Kulkarni');   // draft only
    fireEvent.change(screen.getByLabelText('Show report by'), { target: { value: 'month' } });
    await waitFor(() => expect(lastReportParams).toMatchObject({ dimension: 'month', productIds: [id(5)] }));
    expect(lastReportParams).not.toHaveProperty('salesExecutiveIds');
    fireEvent.change(screen.getByLabelText('Chart metric'), { target: { value: 'weightKg' } });
    await waitFor(() => expect(lastReportParams).toMatchObject({ dimension: 'month', metric: 'weightKg', productIds: [id(5)] }));
    expect(screen.getAllByText(/Filters changed but not applied yet/)[0]).toBeInTheDocument();
    expect(screen.getByRole('button', { name: /^Salesperson/ })).toHaveTextContent('Ravi Kulkarni');
  });

  it('F5. each chip removes one value; Reset clears filters and restores the defaults', async () => {
    setup(`/reports?productIds=${id(1)}&productIds=${id(2)}&salesExecutiveIds=se1&dimension=product&metric=orders&period=lastMonth`);
    await screen.findByText('Product: Product 01');
    fireEvent.click(screen.getByRole('button', { name: 'Remove Product: Product 01' }));
    await waitFor(() => expect(lastReportParams).toMatchObject({ productIds: [id(2)], salesExecutiveIds: ['se1'], dimension: 'product', period: 'lastMonth' }));
    fireEvent.click(screen.getByRole('button', { name: /Reset/ }));
    await waitFor(() => expect(lastReportParams).toEqual({ dimension: 'retailer', metric: 'revenue', period: 'thisMonth', page: 1, perPage: 50 }));
    expect(location).toBe('');
    expect(await screen.findByText('None — all sales')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: /^Product/ })).toHaveTextContent('All');
  });

  it('F6. custom dates: To before From is refused on screen and nothing is requested; a valid range is sent', async () => {
    setup();
    await screen.findByText('Anand Kirana', { selector: 'span' });
    fireEvent.change(screen.getByLabelText('Period'), { target: { value: 'custom' } });
    expect(screen.getByLabelText('From')).toBeEnabled();
    fireEvent.change(screen.getByLabelText('From'), { target: { value: '2026-10-20' } });
    fireEvent.change(screen.getByLabelText('To'), { target: { value: '2026-10-05' } });
    const before = reportCalls.length;
    fireEvent.click(screen.getByRole('button', { name: 'Apply filters' }));
    expect(await screen.findByText('To date must be on or after From date.')).toBeInTheDocument();
    expect(reportCalls.length).toBe(before);
    fireEvent.change(screen.getByLabelText('To'), { target: { value: '2026-10-25' } });
    fireEvent.click(screen.getByRole('button', { name: 'Apply filters' }));
    await waitFor(() => expect(lastReportParams).toMatchObject({ period: 'custom', from: '2026-10-20', to: '2026-10-25' }));
    await waitFor(() => expect(screen.getByTestId('applied-range')).toHaveTextContent('20 Oct 2026 – 25 Oct 2026'));
  });

  it('F7. option lists: server search, pages of 50 with Load more, deleted records labelled', async () => {
    setup();
    await screen.findByText('Anand Kirana', { selector: 'span' });
    fireEvent.click(screen.getByRole('button', { name: /^Product/ }));
    const list = await screen.findByRole('listbox', { name: /^Product/ });
    await within(list).findByText('Product 50');
    expect(within(list).queryByText('Product 51')).not.toBeInTheDocument();
    expect(screen.getByText('Showing 50 of 75')).toBeInTheDocument();
    expect(within(list).getByText('Deleted')).toBeInTheDocument();
    fireEvent.click(screen.getByRole('button', { name: 'Load more' }));
    await within(list).findByText('Product 75');
    expect(apiGet).toHaveBeenCalledWith('/reports/sales-report/options', expect.objectContaining({ type: 'product', page: 2, perPage: 50 }));
    fireEvent.change(screen.getByRole('combobox', { name: 'Search product name or code' }), { target: { value: 'SKU-7' } });
    await waitFor(() => expect(apiGet).toHaveBeenCalledWith('/reports/sales-report/options', expect.objectContaining({ search: 'SKU-7', page: 1 })));
    expect(await within(list).findByText('Product 70')).toBeInTheDocument();
  });

  it('F8. downloads send exactly the applied filters (CSV and Excel)', async () => {
    const fetchMock = vi.fn().mockResolvedValue(new Response(new Blob(['x']), { status: 200 }));
    vi.stubGlobal('fetch', fetchMock);
    URL.createObjectURL = vi.fn(() => 'blob:x');
    URL.revokeObjectURL = vi.fn();
    vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {});
    setup(`/reports?productIds=${id(1)}&salesExecutiveIds=__unassigned__&period=custom&from=2026-10-01&to=2026-10-31&dimension=route`);
    await screen.findByText('Product: Product 01');
    fireEvent.click(screen.getByRole('button', { name: /CSV/ }));
    await waitFor(() => expect(fetchMock).toHaveBeenCalledTimes(1));
    const url = new URL(String(fetchMock.mock.calls[0]![0]), 'http://x');
    expect(url.pathname.endsWith('/reports/sales-report/export.csv')).toBe(true);
    expect(url.searchParams.getAll('productIds[]')).toEqual([id(1)]);
    expect(url.searchParams.getAll('salesExecutiveIds[]')).toEqual(['__unassigned__']);
    expect(Object.fromEntries(['dimension', 'period', 'from', 'to'].map((k) => [k, url.searchParams.get(k)])))
      .toEqual({ dimension: 'route', period: 'custom', from: '2026-10-01', to: '2026-10-31' });
    expect(url.searchParams.has('page')).toBe(false);
    fireEvent.click(screen.getByRole('button', { name: /Excel/ }));
    await waitFor(() => expect(fetchMock).toHaveBeenCalledTimes(2));
    expect(String(fetchMock.mock.calls[1]![0])).toContain('/reports/sales-report/export.xlsx?');
  });

  it('F9. units are never added together on screen; "Unassigned" is translated', async () => {
    setup('/reports?salesExecutiveIds=__unassigned__');
    await screen.findByText('Salesperson: Unassigned');
    // card "Quantity by unit": one entry per unit; table: one line per unit; nowhere 13 (= 10 KG + 3 PCS)
    expect(screen.getByText('Quantity by unit')).toBeInTheDocument();
    expect(screen.getAllByText('10 KG').length).toBeGreaterThanOrEqual(3);
    expect(screen.getAllByText('3 PCS').length).toBeGreaterThanOrEqual(3);
    expect(screen.queryByText(/\b13\b/)).not.toBeInTheDocument();
    expect(screen.queryByText(/10 KG.*3 PCS/)).not.toBeInTheDocument();
  });

  it('F13. Chart metric Quantity with mixed units: nothing combined, a unit is asked for, then ranked and charted in that unit', async () => {
    setup();
    await screen.findByText('Anand Kirana', { selector: 'span' });
    fireEvent.change(screen.getByLabelText('Chart metric'), { target: { value: 'quantity' } });
    expect(await screen.findByText(/These sales are in different units \(KG, PCS\)\. Quantities in different units are never added together/)).toBeInTheDocument();
    expect(lastReportParams).not.toHaveProperty('unit');
    expect(screen.getByLabelText('Unit')).toHaveValue('');
    fireEvent.click(screen.getByRole('button', { name: 'KG' }));
    await waitFor(() => expect(lastReportParams).toMatchObject({ metric: 'quantity', unit: 'KG' }));
    expect(location).toContain('unit=KG');
    expect(await screen.findByText('Top Retailer by quantity (KG)')).toBeInTheDocument();
    expect(screen.queryByText(/different units/)).not.toBeInTheDocument();
    fireEvent.change(screen.getByLabelText('Unit'), { target: { value: 'PCS' } });
    await waitFor(() => expect(lastReportParams).toMatchObject({ unit: 'PCS' }));
    fireEvent.change(screen.getByLabelText('Chart metric'), { target: { value: 'revenue' } });
    await waitFor(() => expect(lastReportParams).toMatchObject({ metric: 'revenue' }));
    expect(lastReportParams).not.toHaveProperty('unit');
    expect(location).not.toContain('unit=');
    expect(screen.queryByLabelText('Unit')).not.toBeInTheDocument();
  });

  it('F14. Marathi and Hindi "… wise" phrases are whole words, not "{label}" + a suffix', async () => {
    act(() => i18n.useLanguage.getState().setLanguage('mr'));
    const { unmount } = setup();
    expect(await screen.findByRole('option', { name: 'तारखेनुसार' })).toBeInTheDocument();
    for (const o of ['दुकानानुसार', 'आठवड्यानुसार', 'महिन्यानुसार', 'दुकानाच्या प्रकारानुसार', 'राज्यानुसार', 'रूट / बीटनुसार']) {
      expect(screen.getByRole('option', { name: o })).toBeInTheDocument();
    }
    expect(screen.queryByText(/तारीखनुसार|महिनानुसार|आठवडानुसार|रक्कमनुसार/)).not.toBeInTheDocument();
    expect(await screen.findByText('विक्री रकमेनुसार आघाडीचे दुकान')).toBeInTheDocument();
    expect(screen.getByText('दुकानानुसार तपशील')).toBeInTheDocument();
    expect(screen.getByText('कराची रक्कम')).toBeInTheDocument();
    expect(screen.getByLabelText('अहवाल यानुसार दाखवा')).toBeInTheDocument();
    unmount();
    act(() => i18n.useLanguage.getState().setLanguage('hi'));
    setup('/reports?dimension=month');
    expect(await screen.findByRole('option', { name: 'महीने के अनुसार' })).toBeInTheDocument();
    expect(screen.getByRole('option', { name: 'हफ़्ते के अनुसार' })).toBeInTheDocument();
    expect(await screen.findByText('महीने के अनुसार बिक्री राशि')).toBeInTheDocument();
    expect(screen.getByText('कर की राशि')).toBeInTheDocument();
    act(() => i18n.useLanguage.getState().setLanguage('en'));
  });

  it('F15. simplified view controls: "Show report by" / "Chart metric", Retailer + Revenue by default, help text, Unit only for Quantity', async () => {
    const { unmount } = setup();
    await screen.findByText('Anand Kirana', { selector: 'span' });
    expect(screen.getByLabelText('Show report by')).toHaveValue('retailer');
    expect(screen.getByLabelText('Chart metric')).toHaveValue('revenue');
    expect(screen.getByText('Filters select the sales. These controls choose how the results are displayed.')).toBeInTheDocument();
    expect(screen.queryByText(/^(Group by|Measure by)$/)).not.toBeInTheDocument();
    expect(screen.queryByLabelText('Unit')).not.toBeInTheDocument();
    for (const metric of ['weightKg', 'volumeLtr', 'orders']) {
      fireEvent.change(screen.getByLabelText('Chart metric'), { target: { value: metric } });
      await waitFor(() => expect(lastReportParams).toMatchObject({ metric }));
      expect(screen.queryByLabelText('Unit')).not.toBeInTheDocument();
    }
    unmount();
    // one unit only: used automatically and shown by name, read-only, no choice asked
    setup(`/reports?productIds=${id(70)}&metric=quantity`);
    await waitFor(() => expect(screen.getByLabelText('Unit')).toHaveValue('KG'));
    const unitBox = screen.getByLabelText('Unit');
    expect(unitBox.tagName).toBe('INPUT');
    expect(unitBox).toHaveAttribute('readonly');
    expect(lastReportParams).not.toHaveProperty('unit');
    expect(screen.queryByText(/different units/)).not.toBeInTheDocument();
    expect(screen.getByText('Top Retailer by quantity (KG)')).toBeInTheDocument();
    // Reset returns to Retailer + Revenue and keeps no unit
    fireEvent.click(screen.getByRole('button', { name: /Reset/ }));
    await waitFor(() => expect(lastReportParams).toMatchObject({ dimension: 'retailer', metric: 'revenue' }));
    expect(lastReportParams).not.toHaveProperty('productIds');
    expect(screen.queryByLabelText('Unit')).not.toBeInTheDocument();
  });

  it('F16. the simplified control wording in हिंदी and मराठी', async () => {
    act(() => i18n.useLanguage.getState().setLanguage('hi'));
    const { unmount } = setup();
    expect(await screen.findByLabelText('रिपोर्ट इसके अनुसार दिखाएँ')).toHaveValue('retailer');
    expect(screen.getByLabelText('चार्ट का माप')).toHaveValue('revenue');
    expect(screen.getByText('फ़िल्टर से बिक्री चुनी जाती है। ये विकल्प तय करते हैं कि परिणाम कैसे दिखें।')).toBeInTheDocument();
    unmount();
    act(() => i18n.useLanguage.getState().setLanguage('mr'));
    setup();
    expect(await screen.findByLabelText('अहवाल यानुसार दाखवा')).toHaveValue('retailer');
    expect(screen.getByLabelText('चार्टचे माप')).toHaveValue('revenue');
    expect(screen.getByText('फिल्टरने विक्री निवडली जाते. हे पर्याय निकाल कसे दाखवायचे ते ठरवतात.')).toBeInTheDocument();
    act(() => i18n.useLanguage.getState().setLanguage('en'));
  });

  it('F10. हिंदी and मराठी: the changed screen is labelled in the chosen language', async () => {
    act(() => i18n.useLanguage.getState().setLanguage('hi'));
    const { unmount } = setup();
    expect(await screen.findByRole('button', { name: 'फ़िल्टर लागू करें' })).toBeInTheDocument();
    expect(screen.getByLabelText('अवधि')).toBeInTheDocument();
    expect(screen.getByRole('option', { name: 'दुकान के अनुसार' })).toBeInTheDocument();
    unmount();
    act(() => i18n.useLanguage.getState().setLanguage('mr'));
    setup();
    expect(await screen.findByRole('button', { name: 'फिल्टर लागू करा' })).toBeInTheDocument();
    expect(await screen.findByText('काहीही नाही — सर्व विक्री')).toBeInTheDocument();
    act(() => i18n.useLanguage.getState().setLanguage('en'));
  });

  it('F11. presets use the India calendar: Monday weeks, last month across a year end', () => {
    expect(presetRange('thisWeek', '2026-10-28')).toEqual(['2026-10-26', '2026-10-28']);
    expect(presetRange('thisWeek', '2026-11-01')).toEqual(['2026-10-26', '2026-11-01']);
    expect(presetRange('lastMonth', '2026-01-10')).toEqual(['2025-12-01', '2025-12-31']);
    expect(presetRange('lastMonth', '2026-03-31')).toEqual(['2026-02-01', '2026-02-28']);
    expect(presetRange('yesterday', '2026-03-01')).toEqual(['2026-02-28', '2026-02-28']);
    // 27 Oct 18:45 UTC is already 28 Oct in India
    expect(istToday(new Date('2026-10-27T18:45:00Z'))).toBe('2026-10-28');
  });

  it('F12. an old bookmark with only from/to opens as a custom range', async () => {
    setup('/reports?from=2026-09-01&to=2026-09-15&dimension=brand');
    await waitFor(() => expect(lastReportParams).toMatchObject({ period: 'custom', from: '2026-09-01', to: '2026-09-15', dimension: 'brand' }));
    expect(screen.getByLabelText('Period')).toHaveValue('custom');
  });
});
