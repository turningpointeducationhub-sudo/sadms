import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import * as React from 'react';
import { MemoryRouter } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi } from 'vitest';

/** New Vehicle Plan — Vehicle Planning Phase 3. */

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

const VEHICLE_1 = {
  id: 'veh1', code: 'VEH-1', registrationNumber: 'MH12AB1234', vehicleType: 'TRUCK',
  maxWeightKg: 1000, maxVolumeLtr: 500, defaultDriverName: 'Ramesh', defaultDriverPhone: '9876543210',
};
const VEHICLE_ZERO_CAPACITY = {
  id: 'veh2', code: 'VEH-2', registrationNumber: 'GJ01CD5678', vehicleType: null,
  maxWeightKg: 0, maxVolumeLtr: 0, defaultDriverName: null, defaultDriverPhone: null,
};
const DRIVER_1 = { id: 'drv1', code: 'DRV-1', name: 'Suresh Kumar', phone: '9123456780', licenseNumber: null };
const GODOWN_1 = { id: 'gd1', code: 'GDN-1', name: 'Main Warehouse', address: '1 Depot Road', latitude: 18.52, longitude: 73.85, isDefault: true };
const GODOWN_2 = { id: 'gd2', code: 'GDN-2', name: 'Secondary Godown', address: null, latitude: null, longitude: null, isDefault: false };

/**
 * Vehicle Planning Phase 7E3D — planningQuantity/planningWeightKg/
 * planningVolumeLtr default to the same value as totalQuantity/
 * totalWeightKg/totalVolumeLtr (the FIRST_TIME no-op every existing test
 * here already assumes); remainingQuantity/remainingWeightKg/
 * remainingVolumeLtr default identically for the same reason.
 * previousPlanNumber defaults to null (no re-plan context). A test that
 * needs REPLAN-shaped data should override the planning/remaining/
 * previousPlanNumber fields explicitly, the same way it already overrides
 * the total fields.
 */
function eligibleOrder(overrides: Record<string, unknown> = {}) {
  const base = {
    orderId: 'o1', orderNumber: 'SO/1', orderDate: '2026-09-01T10:00:00.000Z', status: 'APPROVED',
    retailerId: 'r1', retailerName: 'Shop One', retailerCode: 'SHOP1',
    routeId: 'rt1', routeName: 'Route One', areaId: 'a1', areaName: 'North Zone',
    salesExecutiveId: 'se1', salespersonName: 'Amar Patil',
    totalAmount: 1000, totalQuantity: 10, totalWeightKg: 50, totalVolumeLtr: 20,
    previousPlanNumber: null,
    ...overrides,
  };

  return {
    remainingQuantity: base.totalQuantity, remainingWeightKg: base.totalWeightKg, remainingVolumeLtr: base.totalVolumeLtr,
    planningQuantity: base.totalQuantity, planningWeightKg: base.totalWeightKg, planningVolumeLtr: base.totalVolumeLtr,
    ...base,
  };
}

function eligibleResult(rows: ReturnType<typeof eligibleOrder>[]) {
  return { data: rows, meta: { page: 1, perPage: 25, total: rows.length, totalPages: 1, hasNext: false, hasPrevious: false } };
}

function setup() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(
    <QueryClientProvider client={client}>
      <MemoryRouter initialEntries={['/vehicle-plans/new']}>
        <VehiclePlanCreatePage />
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

describe('VehiclePlanCreatePage', () => {
  beforeEach(() => {
    apiGet.mockReset();
    apiList.mockReset();
    apiPost.mockReset();
    navigate.mockReset();

    apiGet.mockImplementation((url: string) => {
      if (url === '/vehicles/options') return Promise.resolve([VEHICLE_1, VEHICLE_ZERO_CAPACITY]);
      if (url === '/drivers/options') return Promise.resolve([DRIVER_1]);
      if (url === '/godowns/options') return Promise.resolve([GODOWN_1, GODOWN_2]);
      if (url === '/masters/areas/options') return Promise.resolve([{ id: 'a1', label: 'North Zone' }]);
      if (url === '/masters/routes/options') return Promise.resolve([{ id: 'rt1', label: 'Route One' }]);
      if (url === '/sales-executives/options') return Promise.resolve([{ id: 'se1', label: 'Amar Patil' }]);
      if (url === '/vehicle-plans/eligible-salespersons') return Promise.resolve([
        { id: 'se1', label: 'Amar Patil', sublabel: 'E1', inactive: false },
        { id: 'se2', label: 'Amar Patil', sublabel: 'E2', inactive: false },
        { id: 'se3', label: 'Meena Shah', sublabel: 'E3', inactive: false },
        { id: 'se4', label: 'Old Isha', sublabel: 'E4', inactive: true },
      ]);
      if (url === '/retailers/options') return Promise.resolve([{ id: 'r1', label: 'Shop One' }]);
      return Promise.resolve([]);
    });
    apiList.mockImplementation((url: string) => {
      if (url === '/vehicle-plans/eligible-orders') return Promise.resolve(eligibleResult([eligibleOrder()]));
      return Promise.resolve({ data: [], meta: { page: 1, perPage: 25, total: 0, totalPages: 0, hasNext: false, hasPrevious: false } });
    });
  });

  it('6. create page renders', async () => {
    setup();
    expect(await screen.findByText('New Vehicle Plan')).toBeInTheDocument();
  });

  it('7. vehicles load into the select', async () => {
    setup();
    await screen.findByText('New Vehicle Plan');

    const select = await screen.findByLabelText('Vehicle', { exact: false });
    expect(within(select).getByText('VEH-1 — MH12AB1234')).toBeInTheDocument();
  });

  it('8. eligible orders load', async () => {
    setup();
    expect(await screen.findByText('SO/1')).toBeInTheDocument();
  });

  it('9. route filter sends routeId to eligible-orders', async () => {
    const user = userEvent.setup();
    setup();
    await screen.findByText('SO/1');

    await user.selectOptions(screen.getByLabelText(/route \/ beat/i), 'rt1');
    // No route options are seeded here beyond the raw value; assert the call shape instead.
    await vi.waitFor(() => {
      const last = apiList.mock.calls.filter((c) => c[0] === '/vehicle-plans/eligible-orders').at(-1);
      expect(last?.[1]).toMatchObject({ routeId: 'rt1' });
    });
  });

  it('10. area filter sends areaId to eligible-orders', async () => {
    const user = userEvent.setup();
    setup();
    await screen.findByText('SO/1');

    await user.selectOptions(screen.getByLabelText(/^area$/i), 'a1');
    await vi.waitFor(() => {
      const last = apiList.mock.calls.filter((c) => c[0] === '/vehicle-plans/eligible-orders').at(-1);
      expect(last?.[1]).toMatchObject({ areaId: 'a1' });
    });
  });

  const lastFilters = () => apiList.mock.calls.filter((c) => c[0] === '/vehicle-plans/eligible-orders').at(-1)?.[1] as Record<string, string>;

  it('11. salesperson multi-select sends salesExecutiveIds (by id); same-named people stay separate; none = all', async () => {
    const user = userEvent.setup();
    setup();
    await screen.findByText('SO/1');
    expect(lastFilters().salesExecutiveIds).toBeUndefined();

    const box = screen.getByLabelText(/salesperson/i);
    await user.click(box);
    const options = within(await screen.findByRole('listbox')).getAllByRole('option');
    expect(options.map((o) => o.textContent)).toEqual(['Amar Patil (E1)', 'Amar Patil (E2)', 'Meena Shah (E3)', 'Old Isha (E4)inactive']);
    await user.click(options[0]!);
    await user.click(options[1]!);
    await vi.waitFor(() => expect(lastFilters().salesExecutiveIds).toBe('se1,se2'));
    expect(lastFilters().salesExecutiveId).toBeUndefined();

    const chips = screen.getByTestId('ep-se-chips');
    expect(within(chips).getByText(/Amar Patil \(E1\)/)).toBeTruthy();
    expect(within(chips).getByText(/Amar Patil \(E2\)/)).toBeTruthy();

    await user.click(within(chips).getByRole('button', { name: /remove amar patil \(e1\)/i }));
    await vi.waitFor(() => expect(lastFilters().salesExecutiveIds).toBe('se2'));

    await user.click(screen.getByRole('button', { name: /clear all/i }));
    await vi.waitFor(() => expect(lastFilters().salesExecutiveIds).toBeUndefined());
    expect(screen.queryByTestId('ep-se-chips')).toBeNull();
  });

  it('11b. the salesperson list is searchable and an inactive salesperson can be selected', async () => {
    const user = userEvent.setup();
    setup();
    await screen.findByText('SO/1');
    await user.type(screen.getByLabelText(/salesperson/i), 'isha');
    const options = within(await screen.findByRole('listbox')).getAllByRole('option');
    expect(options).toHaveLength(1);
    await user.click(options[0]!);
    await vi.waitFor(() => expect(lastFilters().salesExecutiveIds).toBe('se4'));
  });

  it('11c. specific order dates: explicit mode, sorted, de-duplicated, removable; range values are not sent; quick filters reset', async () => {
    const user = userEvent.setup();
    setup();
    await screen.findByText('SO/1');
    expect(lastFilters().orderDateFrom).toBeTruthy();   // default Today range

    await user.click(screen.getByRole('button', { name: /specific dates/i }));
    await vi.waitFor(() => expect(lastFilters().dateMode).toBe('specific'));
    expect(lastFilters().orderDateFrom).toBeUndefined();
    expect(lastFilters().orderDateTo).toBeUndefined();
    expect(lastFilters().orderDates).toBeUndefined();   // nothing picked yet = every order date

    const add = async (d: string) => {
      const input = screen.getByLabelText(/pick a date to add/i);
      await user.clear(input);
      await user.type(input, d);
      await user.click(screen.getByRole('button', { name: /^add date$/i }));
    };
    await add('2026-11-05');
    await add('2026-11-03');
    await add('2026-11-05');   // duplicate
    await vi.waitFor(() => expect(lastFilters().orderDates).toBe('2026-11-03,2026-11-05'));
    expect(within(screen.getByTestId('ep-date-chips')).getAllByRole('button', { name: /^remove 2026/i })).toHaveLength(2);

    await user.click(screen.getByRole('button', { name: /remove 2026-11-03/i }));
    await vi.waitFor(() => expect(lastFilters().orderDates).toBe('2026-11-05'));

    await user.click(screen.getByRole('button', { name: /^yesterday$/i }));
    await vi.waitFor(() => expect(lastFilters().dateMode).toBeUndefined());
    expect(lastFilters().orderDates).toBeUndefined();
    expect(lastFilters().orderDateFrom).toBeTruthy();
    expect(screen.queryByTestId('ep-date-chips')).toBeNull();
  });

  it('12. retailer filter sends retailerId', async () => {
    const user = userEvent.setup();
    setup();
    await screen.findByText('SO/1');

    await user.selectOptions(screen.getByLabelText(/^retailer$/i), 'r1');
    await vi.waitFor(() => {
      const last = apiList.mock.calls.filter((c) => c[0] === '/vehicle-plans/eligible-orders').at(-1);
      expect(last?.[1]).toMatchObject({ retailerId: 'r1' });
    });
  });

  it('13. search sends the search term', async () => {
    const user = userEvent.setup();
    setup();
    await screen.findByText('SO/1');

    await user.type(screen.getByPlaceholderText(/order number, retailer name or code/i), 'FINDME');
    await vi.waitFor(() => {
      const last = apiList.mock.calls.filter((c) => c[0] === '/vehicle-plans/eligible-orders').at(-1);
      expect(last?.[1]).toMatchObject({ search: 'FINDME' });
    }, { timeout: 2000 });
  });

  it('14. multi-select tracks checked orders', async () => {
    apiList.mockImplementation((url: string) => {
      if (url === '/vehicle-plans/eligible-orders') {
        return Promise.resolve(eligibleResult([
          eligibleOrder({ orderId: 'o1', orderNumber: 'SO/1' }),
          eligibleOrder({ orderId: 'o2', orderNumber: 'SO/2' }),
        ]));
      }
      return Promise.resolve({ data: [], meta: { page: 1, perPage: 25, total: 0, totalPages: 0, hasNext: false, hasPrevious: false } });
    });
    const user = userEvent.setup();
    setup();
    await screen.findByText('SO/1');

    await user.click(screen.getByLabelText('Select SO/1'));
    // P35 — the counts line shows eligible (ready) and selected orders together.
    expect(await screen.findByText('2 ready · 1 selected')).toBeInTheDocument();

    await user.click(screen.getByLabelText('Select SO/2'));
    expect(await screen.findByText('2 ready · 2 selected')).toBeInTheDocument();
  });

  it('15. selected summary totals are computed client-side', async () => {
    apiList.mockImplementation((url: string) => {
      if (url === '/vehicle-plans/eligible-orders') {
        return Promise.resolve(eligibleResult([
          eligibleOrder({ orderId: 'o1', orderNumber: 'SO/1', totalAmount: 1000, totalQuantity: 10, totalWeightKg: 50, totalVolumeLtr: 20 }),
          eligibleOrder({ orderId: 'o2', orderNumber: 'SO/2', retailerId: 'r2', totalAmount: 500, totalQuantity: 5, totalWeightKg: 25, totalVolumeLtr: 10 }),
        ]));
      }
      return Promise.resolve({ data: [], meta: { page: 1, perPage: 25, total: 0, totalPages: 0, hasNext: false, hasPrevious: false } });
    });
    const user = userEvent.setup();
    setup();
    await screen.findByText('SO/1');

    await user.click(screen.getByLabelText('Select SO/1'));
    await user.click(screen.getByLabelText('Select SO/2'));

    expect(await screen.findByText('₹1,500.00')).toBeInTheDocument();
    // Both "Selected Orders" (2 orders) and "Retailers" (2 distinct
    // retailers) render the literal text "2" — assert at least the expected
    // count exists rather than pinning a single ambiguous match.
    expect(screen.getAllByText('2').length).toBeGreaterThanOrEqual(2);
  });

  it('16. selecting a vehicle prefills default driver fields', async () => {
    const user = userEvent.setup();
    setup();
    await screen.findByText('SO/1');

    await user.selectOptions(screen.getByLabelText('Vehicle', { exact: false }), 'veh1');

    expect(await screen.findByLabelText('Driver name')).toHaveValue('Ramesh');
    expect(screen.getByLabelText('Driver phone')).toHaveValue('9876543210');
  });

  it('16b. driver options load into the driver select', async () => {
    setup();
    await screen.findByText('SO/1');

    const select = await screen.findByLabelText('Driver', { exact: true });
    expect(within(select).getByText('DRV-1 — Suresh Kumar')).toBeInTheDocument();
  });

  it('16c. selecting a driver stores driverId and shows its name/phone', async () => {
    const user = userEvent.setup();
    setup();
    await screen.findByText('SO/1');

    await user.selectOptions(screen.getByLabelText('Driver', { exact: true }), 'drv1');

    expect(screen.getByLabelText('Driver name')).toHaveValue('Suresh Kumar');
    expect(screen.getByLabelText('Driver phone')).toHaveValue('9123456780');
  });

  it('16d. no driver selected preserves the existing vehicle-default/free-text behavior', async () => {
    const user = userEvent.setup();
    setup();
    await screen.findByText('SO/1');

    await user.selectOptions(screen.getByLabelText('Vehicle', { exact: false }), 'veh1');

    // Driver left unselected — the vehicle-default prefill from test 16
    // still applies, and the name/phone fields remain independently
    // editable (not locked to a Driver Master row).
    expect(screen.getByLabelText('Driver name')).toHaveValue('Ramesh');
    expect(screen.getByLabelText('Driver name')).not.toBeDisabled();
  });

  it('16e. selecting a driver disables the free-text name/phone fields', async () => {
    const user = userEvent.setup();
    setup();
    await screen.findByText('SO/1');

    await user.selectOptions(screen.getByLabelText('Driver', { exact: true }), 'drv1');

    expect(screen.getByLabelText('Driver name')).toBeDisabled();
    expect(screen.getByLabelText('Driver phone')).toBeDisabled();
  });

  it('16f. the create payload includes driverId when a driver is selected', async () => {
    apiPost.mockResolvedValue({ id: 'newplan1' });
    const user = userEvent.setup();
    setup();
    await screen.findByText('SO/1');

    await user.click(screen.getByLabelText('Select SO/1'));
    await user.selectOptions(screen.getByLabelText('Vehicle', { exact: false }), 'veh1');
    await user.selectOptions(screen.getByLabelText('Driver', { exact: true }), 'drv1');
    await user.click(screen.getByRole('button', { name: /save draft/i }));

    await vi.waitFor(() => expect(apiPost).toHaveBeenCalled());
    const [, payload] = apiPost.mock.calls[0];
    expect(payload).toMatchObject({ driverId: 'drv1' });
  });

  it('16g. the create payload sends driverId: null when no driver is selected', async () => {
    apiPost.mockResolvedValue({ id: 'newplan1' });
    const user = userEvent.setup();
    setup();
    await screen.findByText('SO/1');

    await user.click(screen.getByLabelText('Select SO/1'));
    await user.selectOptions(screen.getByLabelText('Vehicle', { exact: false }), 'veh1');
    await user.click(screen.getByRole('button', { name: /save draft/i }));

    await vi.waitFor(() => expect(apiPost).toHaveBeenCalled());
    const [, payload] = apiPost.mock.calls[0];
    expect(payload).toMatchObject({ driverId: null });
  });

  it('17. capacity utilisation is shown once a vehicle and orders are selected', async () => {
    const user = userEvent.setup();
    setup();
    await screen.findByText('SO/1');

    await user.click(screen.getByLabelText('Select SO/1'));
    await user.selectOptions(screen.getByLabelText('Vehicle', { exact: false }), 'veh1');

    // 50kg / 1000kg = 5.0% utilised
    expect(await screen.findByText('5.0% utilised')).toBeInTheDocument();
  });

  it('18. an over-capacity selection shows a warning but does not block', async () => {
    apiList.mockImplementation((url: string) => {
      if (url === '/vehicle-plans/eligible-orders') {
        return Promise.resolve(eligibleResult([eligibleOrder({ totalWeightKg: 5000 })]));
      }
      return Promise.resolve({ data: [], meta: { page: 1, perPage: 25, total: 0, totalPages: 0, hasNext: false, hasPrevious: false } });
    });
    const user = userEvent.setup();
    setup();
    await screen.findByText('SO/1');

    await user.click(screen.getByLabelText('Select SO/1'));
    await user.selectOptions(screen.getByLabelText('Vehicle', { exact: false }), 'veh1');

    expect(await screen.findByText('Weight capacity exceeded', { exact: false })).toBeInTheDocument();
    expect(screen.getByRole('button', { name: /save draft/i })).not.toBeDisabled();
  });

  it('19. zero vehicle capacity shows N/A, not a divide-by-zero', async () => {
    const user = userEvent.setup();
    setup();
    await screen.findByText('SO/1');

    await user.click(screen.getByLabelText('Select SO/1'));
    await user.selectOptions(screen.getByLabelText('Vehicle', { exact: false }), 'veh2');

    expect(await screen.findAllByText('N/A — capacity not configured')).toHaveLength(2);
  });

  it('20. the create payload matches the selected state', async () => {
    apiPost.mockResolvedValue({ id: 'newplan1' });
    const user = userEvent.setup();
    setup();
    await screen.findByText('SO/1');

    await user.click(screen.getByLabelText('Select SO/1'));
    await user.selectOptions(screen.getByLabelText('Vehicle', { exact: false }), 'veh1');
    await user.click(screen.getByRole('button', { name: /save draft/i }));

    await vi.waitFor(() => expect(apiPost).toHaveBeenCalled());
    const [url, payload] = apiPost.mock.calls[0];
    expect(url).toBe('/vehicle-plans');
    expect(payload).toMatchObject({
      vehicleId: 'veh1', driverName: 'Ramesh', driverPhone: '9876543210', orderIds: ['o1'],
    });
  });

  it('21. a successful create navigates to the plan detail page', async () => {
    apiPost.mockResolvedValue({ id: 'newplan1' });
    const user = userEvent.setup();
    setup();
    await screen.findByText('SO/1');

    await user.click(screen.getByLabelText('Select SO/1'));
    await user.selectOptions(screen.getByLabelText('Vehicle', { exact: false }), 'veh1');
    await user.click(screen.getByRole('button', { name: /save draft/i }));

    await vi.waitFor(() => expect(navigate).toHaveBeenCalledWith('/vehicle-plans/newplan1'));
  });

  it('22. a 409 conflict error is shown, not swallowed into a generic message', async () => {
    // parseApiError falls back to error.message for anything that isn't a
    // real AxiosError (see PaymentCollectionSummaryPage.test.tsx's identical
    // pattern) — a plain Error is enough to exercise that fallback path.
    apiPost.mockRejectedValue(new Error('Order SO/1 is already assigned to vehicle plan VP/2026-27/00003.'));
    const user = userEvent.setup();
    setup();
    await screen.findByText('SO/1');

    await user.click(screen.getByLabelText('Select SO/1'));
    await user.selectOptions(screen.getByLabelText('Vehicle', { exact: false }), 'veh1');
    await user.click(screen.getByRole('button', { name: /save draft/i }));

    expect(await screen.findByText(/already assigned to vehicle plan VP\/2026-27\/00003/i)).toBeInTheDocument();
  });

  // ---- Godown / Dispatch Location — Vehicle Planning Phase 5E -----------

  it('23. godown options load, and the tenant default is pre-selected automatically', async () => {
    setup();
    await screen.findByText('SO/1');

    const select = await screen.findByLabelText(/starting godown/i);
    await vi.waitFor(() => expect(select).toHaveValue('gd1'));
    expect(within(select).getByText('Main Warehouse (Default)')).toBeInTheDocument();
    expect(within(select).getByText('Secondary Godown')).toBeInTheDocument();
  });

  it('24. selecting a different godown overrides the default pre-selection', async () => {
    const user = userEvent.setup();
    setup();
    await screen.findByText('SO/1');

    const select = await screen.findByLabelText(/starting godown/i);
    await vi.waitFor(() => expect(select).toHaveValue('gd1'));

    await user.selectOptions(select, 'gd2');
    expect(select).toHaveValue('gd2');
  });

  it('25. the create payload includes the pre-selected default godownId', async () => {
    apiPost.mockResolvedValue({ id: 'newplan1' });
    const user = userEvent.setup();
    setup();
    await screen.findByText('SO/1');
    await vi.waitFor(() => expect(screen.getByLabelText(/starting godown/i)).toHaveValue('gd1'));

    await user.click(screen.getByLabelText('Select SO/1'));
    await user.selectOptions(screen.getByLabelText('Vehicle', { exact: false }), 'veh1');
    await user.click(screen.getByRole('button', { name: /save draft/i }));

    await vi.waitFor(() => expect(apiPost).toHaveBeenCalled());
    const [, payload] = apiPost.mock.calls[0];
    expect(payload).toMatchObject({ godownId: 'gd1' });
  });

  it('26. explicitly clearing the godown selection sends godownId: null', async () => {
    apiPost.mockResolvedValue({ id: 'newplan1' });
    const user = userEvent.setup();
    setup();
    await screen.findByText('SO/1');
    const select = await screen.findByLabelText(/starting godown/i);
    await vi.waitFor(() => expect(select).toHaveValue('gd1'));

    await user.selectOptions(select, '');
    await user.click(screen.getByLabelText('Select SO/1'));
    await user.selectOptions(screen.getByLabelText('Vehicle', { exact: false }), 'veh1');
    await user.click(screen.getByRole('button', { name: /save draft/i }));

    await vi.waitFor(() => expect(apiPost).toHaveBeenCalled());
    const [, payload] = apiPost.mock.calls[0];
    expect(payload).toMatchObject({ godownId: null });
  });

  it('27. a godown with no captured GPS shows "GPS not captured" in the preview', async () => {
    const user = userEvent.setup();
    setup();
    await screen.findByText('SO/1');
    const select = await screen.findByLabelText(/starting godown/i);
    await vi.waitFor(() => expect(select).toHaveValue('gd1'));

    await user.selectOptions(select, 'gd2');
    expect(await screen.findByText(/gps not captured/i)).toBeInTheDocument();
  });
});
