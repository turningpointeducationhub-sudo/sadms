import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import * as React from 'react';
import { MemoryRouter } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi } from 'vitest';

/**
 * P37 — Vehicle Plan Summary: Plan/Trip Date label, one group + download per vehicle, narrow to one plan, and the invoice
 * number column in Detailed Items. Synthetic data only.
 */

const apiGet = vi.fn();
vi.mock('@/lib/api', async () => {
  const actual = await vi.importActual<typeof import('@/lib/api')>('@/lib/api');
  return { ...actual, apiGet: (...args: unknown[]) => apiGet(...args), getAccessToken: () => 'tok' };
});
vi.mock('@/hooks/useOptions', () => ({ useOptions: () => ({ asSelect: () => [{ value: 'v1', label: 'V1 — MH12AB1234' }, { value: 'v2', label: 'V2 — MH14ZZ0001' }] }) }));

const { VehiclePlanSummaryPage } = await import('@/pages/VehiclePlanSummaryPage');

const row = (planId: string, vehicleId: string, reg: string, planNumber: string) => ({
  planId, vehicleId, planNumber, planDate: '2026-11-07', status: 'PLANNED', vehicleRegistrationNumber: reg, vehicleType: 'TRUCK',
  driverName: 'D', driverPhone: '9', startingGodown: null, stopCount: 1, orderCount: 1, totalQuantity: 1, totalWeightKg: 1, dispatchedAt: null, completedAt: null,
});
const rows = [row('p1', 'v1', 'MH12AB1234', 'VP/1'), row('p2', 'v1', 'MH12AB1234', 'VP/2'), row('p3', 'v2', 'MH14ZZ0001', 'VP/3')];

function details() {
  return {
    from: '2026-11-07', to: '2026-11-07', productColumns: [], notes: [], plans: [],
    items: [
      { planNumber: 'VP/1', planDate: '2026-11-07', planStatus: 'PLANNED', vehicleRegistrationNumber: 'MH12AB1234', driverName: 'D', stopSequence: 1, retailerName: 'Shop', retailerCode: 'R', retailerPhone: null,
        areaAddress: '', orderNumber: 'SO/1', invoiceNumbers: ['INV/9'], orderStatus: 'PACKED', productName: 'Rice', sku: 'S', unit: 'KG', orderedQuantity: 1, itemWeightKg: 1, orderTotalAmount: 100, plannedTripQuantity: 1, plannedTripWeightKg: 1 },
      { planNumber: 'VP/3', planDate: '2026-11-07', planStatus: 'PLANNED', vehicleRegistrationNumber: 'MH14ZZ0001', driverName: 'D', stopSequence: 1, retailerName: 'Shop', retailerCode: 'R', retailerPhone: null,
        areaAddress: '', orderNumber: 'SO/3', invoiceNumbers: [], orderStatus: 'PACKED', productName: 'Rice', sku: 'S', unit: 'KG', orderedQuantity: 1, itemWeightKg: 1, orderTotalAmount: 100, plannedTripQuantity: 1, plannedTripWeightKg: 1 },
    ],
  };
}

function setup(path = '/reports/vehicle-plan-summary') {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(
    <QueryClientProvider client={client}><MemoryRouter initialEntries={[path]}><VehiclePlanSummaryPage /></MemoryRouter></QueryClientProvider>,
  );
}

describe('VehiclePlanSummaryPage — P37 vehicle view', () => {
  const fetchMock = vi.fn();
  beforeEach(() => {
    apiGet.mockReset(); fetchMock.mockReset();
    apiGet.mockImplementation((url: string, q: Record<string, string>) => {
      if (url === '/reports/vehicle-plan-summary/order-details') return Promise.resolve(details());
      if (url === '/reports/vehicle-plan-summary') {
        const r = q?.vehicleId ? rows.filter((x) => x.vehicleId === q.vehicleId) : rows;
        return Promise.resolve({ from: q.from, to: q.to, totals: { plans: r.length, orders: r.length, stops: r.length, quantity: 0, weightKg: 0 }, rows: r });
      }
      return Promise.resolve([]);
    });
    fetchMock.mockResolvedValue({ ok: true, blob: () => Promise.resolve(new Blob(['x'])), headers: new Headers({ 'Content-Disposition': 'attachment; filename="vehicle-plan-summary_MH12AB1234_2026-11-07.xlsx"' }) });
    vi.stubGlobal('fetch', fetchMock);
    (URL as unknown as { createObjectURL: () => string }).createObjectURL = () => 'blob:x';
    (URL as unknown as { revokeObjectURL: () => void }).revokeObjectURL = () => undefined;
    vi.stubEnv('VITE_API_URL', 'https://api.test/v1');
  });

  it('labels the date filter as Plan / Trip Date, not an order date', async () => {
    setup();
    expect(await screen.findByLabelText(/plan \/ trip date/i)).toBeTruthy();
  });

  it('shows one group per vehicle, each with its own download that asks only for that vehicle', async () => {
    const user = userEvent.setup();
    setup();
    const groups = await screen.findByTestId('vehicle-groups');
    const buttons = within(groups).getAllByRole('button', { name: /download this vehicle/i });
    expect(buttons).toHaveLength(2);
    expect(within(groups).getByText(/MH12AB1234/)).toBeTruthy();
    expect(within(groups).getByText(/VP\/1, VP\/2/)).toBeTruthy();   // several plans of one vehicle, grouped

    await user.click(buttons[1]!);
    await waitFor(() => expect(fetchMock).toHaveBeenCalled());
    const url = String(fetchMock.mock.calls[0]![0]);
    expect(url).toContain('/reports/vehicle-plan-summary/vehicle-export.xlsx?');
    expect(url).toContain('vehicleId=v2');
    expect(url).not.toContain('vehicleId=v1');
    expect(url).not.toContain('planId');
  });

  it('with a vehicle chosen, offers its plans and narrows the download to one plan', async () => {
    const user = userEvent.setup();
    setup('/reports/vehicle-plan-summary?vehicleId=v1');
    const planSelect = await screen.findByLabelText(/^plan$/i);
    await waitFor(() => expect(within(planSelect).getAllByRole('option').length).toBe(3));
    await user.selectOptions(planSelect, 'p2');
    await user.click(await screen.findByRole('button', { name: /download this vehicle/i }));
    await waitFor(() => expect(fetchMock).toHaveBeenCalled());
    const url = String(fetchMock.mock.calls[0]![0]);
    expect(url).toContain('vehicleId=v1');
    expect(url).toContain('planId=p2');
  });

  it('Detailed Items has an Invoice Number column: the real number, or Not generated', async () => {
    const user = userEvent.setup();
    setup();
    await user.click(await screen.findByRole('tab', { name: /detailed items/i }));
    expect(await screen.findByRole('columnheader', { name: 'Invoice Number' })).toBeTruthy();
    expect(screen.getByText('INV/9')).toBeTruthy();
    expect(screen.getAllByText('Not generated').length).toBeGreaterThan(0);
    expect(screen.getByText('SO/1')).toBeTruthy();   // the order number column is kept
  });
});
