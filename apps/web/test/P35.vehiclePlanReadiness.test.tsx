import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import * as React from 'react';
import { MemoryRouter } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { useLanguage } from '@/i18n';
import { ApiError } from '@/lib/api';

/**
 * P35 — New Vehicle Plan: "Ready for Vehicle Assignment" list with order-date filters independent of the plan date,
 * page / all-pages selection, counts, selection pruning, driver check, and the all-or-nothing save conflict panel.
 */

const apiGet = vi.fn();
const apiList = vi.fn();
const apiPost = vi.fn();
const navigate = vi.fn();

vi.mock('@/lib/api', async () => {
  const actual = await vi.importActual<typeof import('@/lib/api')>('@/lib/api');
  return {
    ...actual,
    apiGet: (...args: unknown[]) => apiGet(...args),
    apiList: (...args: unknown[]) => apiList(...args),
    apiPost: (...args: unknown[]) => apiPost(...args),
  };
});
vi.mock('react-router-dom', async () => {
  const actual = await vi.importActual<typeof import('react-router-dom')>('react-router-dom');
  return { ...actual, useNavigate: () => navigate };
});

const { VehiclePlanCreatePage } = await import('@/pages/VehiclePlanCreatePage');
const { istDate } = await import('@/components/vehiclePlans/EligibleOrdersPicker');

function row(n: number, overrides: Record<string, unknown> = {}) {
  return {
    orderId: `o${n}`, orderNumber: `SO/${n}`, orderDate: '2026-10-27 20:00:00.000', status: 'PACKED',
    retailerId: 'r1', retailerName: 'Shop One', retailerCode: 'SHOP1', routeId: null, routeName: null, areaId: null, areaName: null,
    salesExecutiveId: null, salespersonName: null, totalAmount: 100, totalQuantity: 1, totalWeightKg: 2, totalVolumeLtr: 0,
    remainingQuantity: 1, remainingWeightKg: 2, remainingVolumeLtr: 0, planningQuantity: 1, planningWeightKg: 2, planningVolumeLtr: 0,
    previousPlanNumber: null, ...overrides,
  };
}
const meta = (total: number, page = 1) => ({ page, perPage: 25, total, totalPages: Math.max(1, Math.ceil(total / 25)), hasNext: page * 25 < total, hasPrevious: page > 1 });
const VEHICLE = { id: 'veh1', code: 'V-1', registrationNumber: 'MH12AB1234', vehicleType: null, maxWeightKg: 1000, maxVolumeLtr: 0, defaultDriverName: null, defaultDriverPhone: null };
const DRIVER = { id: 'drv1', code: 'D-1', name: 'Suresh', phone: '9123456780', licenseNumber: null };

/** 30 matching orders: page 1 = SO/1..SO/25, page 2 = SO/26..SO/30; all=1 returns all 30. */
let matching = Array.from({ length: 30 }, (_, i) => row(i + 1));
function eligibleCalls(): Record<string, string>[] {
  return apiList.mock.calls.filter(([url]) => url === '/vehicle-plans/eligible-orders').map(([, params]) => params as Record<string, string>);
}

function setup() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(
    <QueryClientProvider client={client}>
      <MemoryRouter initialEntries={['/vehicle-plans/new']}><VehiclePlanCreatePage /></MemoryRouter>
    </QueryClientProvider>,
  );
}

describe('P35 New Vehicle Plan — ready orders', () => {
  beforeEach(() => {
    useLanguage.setState({ lang: 'en' });
    apiGet.mockReset(); apiList.mockReset(); apiPost.mockReset(); navigate.mockReset();
    matching = Array.from({ length: 30 }, (_, i) => row(i + 1));
    apiGet.mockImplementation((url: string) => {
      if (url === '/vehicles/options') return Promise.resolve([VEHICLE]);
      if (url === '/drivers/options') return Promise.resolve([DRIVER]);
      return Promise.resolve([]);
    });
    apiList.mockImplementation((url: string, params: Record<string, string>) => {
      if (url !== '/vehicle-plans/eligible-orders') return Promise.resolve({ data: [], meta: meta(0) });
      if (params.all === '1') return Promise.resolve({ data: matching, meta: { ...meta(matching.length), perPage: matching.length } });
      const page = Number(params.page ?? 1);
      return Promise.resolve({ data: matching.slice((page - 1) * 25, page * 25), meta: meta(matching.length, page) });
    });
  });

  it('P1. defaults: Ready for Vehicle Assignment, order dates = today in India, mode=ready, and no planDate is ever sent', async () => {
    setup();
    await screen.findByText('SO/1');
    expect(screen.getAllByText('Ready for Vehicle Assignment').length).toBeGreaterThan(0);
    const first = eligibleCalls()[0]!;
    expect(first).toMatchObject({ mode: 'ready', orderDateFrom: istDate(), orderDateTo: istDate() });
    expect(eligibleCalls().every((p) => !('planDate' in p) && !('status' in p))).toBe(true);
    expect(screen.queryByText(/Approved, Packed, or a released Out for Delivery/)).toBeNull();
  });

  it('P2. changing the Plan date does not change the order-date filters or refetch the list', async () => {
    const user = userEvent.setup();
    setup();
    await screen.findByText('SO/1');
    const before = eligibleCalls().length;
    const planDate = screen.getByLabelText('Plan date (delivery run)', { exact: false });
    await user.clear(planDate);
    await user.type(planDate, '2030-01-15');
    expect(eligibleCalls().length).toBe(before);
    expect(screen.getByLabelText('Order date from')).toHaveValue(istDate());
    expect(screen.getByText('The day of the delivery run. It does not filter the orders above.')).toBeInTheDocument();
  });

  it('P3. quick filters: Yesterday and All dates (pending assignment)', async () => {
    const user = userEvent.setup();
    setup();
    await screen.findByText('SO/1');
    await user.click(screen.getByRole('button', { name: 'Yesterday' }));
    await waitFor(() => expect(eligibleCalls().at(-1)).toMatchObject({ orderDateFrom: istDate(-1), orderDateTo: istDate(-1) }));
    await user.click(screen.getByRole('button', { name: 'All dates (pending assignment)' }));
    await waitFor(() => {
      const last = eligibleCalls().at(-1)!;
      expect('orderDateFrom' in last || 'orderDateTo' in last).toBe(false);
    });
  });

  it('P4. order date column shows the India date (a 20:00 UTC booking is the next India day)', async () => {
    setup();
    await screen.findByText('SO/1');
    expect(screen.getAllByText('Order date').length).toBeGreaterThan(0);
    expect(screen.getAllByText(/28 Oct 2026/).length).toBeGreaterThan(0);
  });

  it('P5. counts; "Select all on this page" selects only the 25 visible; "Select all 30 matching" selects across pages', async () => {
    const user = userEvent.setup();
    setup();
    await screen.findByText('SO/1');
    expect(screen.getByTestId('ep-counts')).toHaveTextContent('30 ready · 0 selected');
    await user.click(screen.getByRole('button', { name: 'Select all on this page (25)' }));
    expect(screen.getByTestId('ep-counts')).toHaveTextContent('30 ready · 25 selected');
    await user.click(screen.getByRole('button', { name: 'Select all 30 matching orders (all pages)' }));
    await waitFor(() => expect(screen.getByTestId('ep-counts')).toHaveTextContent('30 ready · 30 selected'));
    expect(eligibleCalls().some((p) => p.all === '1')).toBe(true);
    await user.click(screen.getByRole('button', { name: 'Clear selection' }));
    expect(screen.getByTestId('ep-counts')).toHaveTextContent('30 ready · 0 selected');
  });

  it('P6. when the filters change, selected orders that no longer match are removed, and the screen says so', async () => {
    const user = userEvent.setup();
    setup();
    await screen.findByText('SO/1');
    await user.click(screen.getByLabelText('Select SO/1'));
    await user.click(screen.getByLabelText('Select SO/2'));
    matching = [row(2)];
    await user.click(screen.getByRole('button', { name: 'Yesterday' }));
    expect(await screen.findByText('1 selected order(s) no longer match the filters and were removed from the selection.')).toBeInTheDocument();
    expect(screen.getByTestId('ep-counts')).toHaveTextContent('1 ready · 1 selected');
  });

  it('P7. empty state wording', async () => {
    matching = [];
    setup();
    expect(await screen.findByText('No unassigned ready orders match the selected dates and filters.')).toBeInTheDocument();
  });

  it('P8. a driver is required before saving (no Driver Master and no name/phone)', async () => {
    const user = userEvent.setup();
    setup();
    await screen.findByText('SO/1');
    await user.click(screen.getByLabelText('Select SO/1'));
    await user.selectOptions(await screen.findByLabelText('Vehicle', { exact: false }), 'veh1');
    await user.click(screen.getByRole('button', { name: 'Save Draft' }));
    expect(await screen.findByText('Select a driver, or enter the driver name and 10-digit phone.')).toBeInTheDocument();
    expect(apiPost).not.toHaveBeenCalled();
  });

  it('P9. a save conflict lists the orders, removes them from the selection and refreshes the list; nothing navigates', async () => {
    const user = userEvent.setup();
    apiPost.mockRejectedValueOnce(new ApiError({
      code: 'CONFLICT', message: 'The plan was not saved. These orders cannot be assigned: SO/2 is already assigned to vehicle plan VP/9 (draft).',
      details: { orderIds: ['SO/2 is already assigned to vehicle plan VP/9 (draft)'], conflicts: ['SO/2 is already assigned to vehicle plan VP/9 (draft)'], conflictOrderIds: ['o2'] },
    }));
    setup();
    await screen.findByText('SO/1');
    await user.click(screen.getByLabelText('Select SO/1'));
    await user.click(screen.getByLabelText('Select SO/2'));
    await user.selectOptions(await screen.findByLabelText('Vehicle', { exact: false }), 'veh1');
    await user.selectOptions(screen.getByLabelText('Driver'), 'drv1');
    const callsBefore = eligibleCalls().length;
    await user.click(screen.getByRole('button', { name: 'Save Draft' }));
    const alert = await screen.findByRole('alert');
    expect(within(alert).getByText('These orders changed after the list was loaded')).toBeInTheDocument();
    expect(within(alert).getByText('SO/2 is already assigned to vehicle plan VP/9 (draft)')).toBeInTheDocument();
    expect(apiPost).toHaveBeenCalledWith('/vehicle-plans', expect.objectContaining({ orderIds: ['o1', 'o2'], driverId: 'drv1' }));
    await waitFor(() => expect(screen.getByTestId('ep-counts')).toHaveTextContent('· 1 selected'));
    await waitFor(() => expect(eligibleCalls().length).toBeGreaterThan(callsBefore));
    expect(navigate).not.toHaveBeenCalled();
  });

  it('P10. the list labels follow the interface language (हिंदी)', async () => {
    useLanguage.setState({ lang: 'hi' });
    setup();
    await screen.findByText('SO/1');
    expect(screen.getAllByText('वाहन असाइनमेंट के लिए तैयार').length).toBeGreaterThan(0);
    expect(screen.getByRole('button', { name: 'बीता कल' })).toBeInTheDocument();
    useLanguage.setState({ lang: 'en' });
  });
});
