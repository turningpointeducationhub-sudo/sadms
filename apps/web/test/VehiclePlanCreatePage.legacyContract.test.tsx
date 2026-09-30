import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import * as React from 'react';
import { MemoryRouter } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi } from 'vitest';

/**
 * Vehicle Planning Phase 7G4 — New Vehicle Plan against the eligible-orders
 * payload the currently-deployed production backend returns: totals only, NO
 * 7E3D planning and remaining fields and NO previousPlanNumber. Regression for
 * NaN totals and a silently-dead over-capacity warning.
 */

const apiGet = vi.fn();
const apiList = vi.fn();
vi.mock('@/lib/api', async () => {
  const actual = await vi.importActual<typeof import('@/lib/api')>('@/lib/api');
  return {
    ...actual,
    apiGet: (...args: unknown[]) => apiGet(...args),
    apiList: (...args: unknown[]) => apiList(...args),
    apiPost: vi.fn(),
  };
});
vi.mock('react-router-dom', async () => {
  const actual = await vi.importActual<typeof import('react-router-dom')>('react-router-dom');
  return { ...actual, useNavigate: () => vi.fn() };
});

const { VehiclePlanCreatePage } = await import('@/pages/VehiclePlanCreatePage');

const VEHICLE = {
  id: 'veh1', code: 'VEH-1', registrationNumber: 'MH12AB1234', vehicleType: 'TRUCK',
  maxWeightKg: 1000, maxVolumeLtr: 500, defaultDriverName: 'Ramesh', defaultDriverPhone: '9876543210',
};

function legacyEligibleOrder(overrides: Record<string, unknown> = {}) {
  return {
    orderId: 'o1', orderNumber: 'SO/1', orderDate: '2026-09-01T10:00:00.000Z', status: 'APPROVED',
    retailerId: 'r1', retailerName: 'Shop One', retailerCode: 'SHOP1',
    routeId: 'rt1', routeName: 'Route One', areaId: 'a1', areaName: 'North Zone',
    salesExecutiveId: 'se1', salespersonName: 'Amar Patil',
    totalAmount: 1000, totalQuantity: 10, totalWeightKg: 50, totalVolumeLtr: 20,
    ...overrides,
  };
}

function listResult(rows: unknown[]) {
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

describe('VehiclePlanCreatePage — legacy production eligible-orders payload', () => {
  beforeEach(() => {
    apiGet.mockReset();
    apiList.mockReset();
    apiGet.mockImplementation((url: string) => {
      if (url === '/vehicles/options') return Promise.resolve([VEHICLE]);
      return Promise.resolve([]);
    });
  });

  it('L6. picker rows and selected totals are finite numbers', async () => {
    apiList.mockImplementation((url: string) =>
      Promise.resolve(url === '/vehicle-plans/eligible-orders'
        ? listResult([legacyEligibleOrder(), legacyEligibleOrder({ orderId: 'o2', orderNumber: 'SO/2', retailerId: 'r2', totalQuantity: 5, totalWeightKg: 25, totalVolumeLtr: 10 })])
        : listResult([])));
    const user = userEvent.setup();
    setup();
    await screen.findByText('SO/1');
    expect(document.body.textContent).not.toMatch(/NaN/);

    await user.click(screen.getByLabelText('Select SO/1'));
    await user.click(screen.getByLabelText('Select SO/2'));
    expect(await screen.findByText('75.000 KG')).toBeInTheDocument(); // 50 + 25
    expect(screen.getByText('30.000 L')).toBeInTheDocument(); // 20 + 10
    expect(document.body.textContent).not.toMatch(/NaN/);
  });

  it('L7. the over-capacity warning still fires (NaN > max is false, which silently disabled it)', async () => {
    apiList.mockImplementation((url: string) =>
      Promise.resolve(url === '/vehicle-plans/eligible-orders'
        ? listResult([legacyEligibleOrder({ totalWeightKg: 5000 })])
        : listResult([])));
    const user = userEvent.setup();
    setup();
    await screen.findByText('SO/1');
    await user.click(screen.getByLabelText('Select SO/1'));
    await user.selectOptions(screen.getByLabelText('Vehicle', { exact: false }), 'veh1');

    expect(await screen.findByText('Weight capacity exceeded', { exact: false })).toBeInTheDocument();
  });

  it('L8. a legacy row shows no "Previous Plan" badge', async () => {
    apiList.mockImplementation((url: string) =>
      Promise.resolve(url === '/vehicle-plans/eligible-orders' ? listResult([legacyEligibleOrder()]) : listResult([])));
    setup();
    await screen.findByText('SO/1');
    expect(screen.queryByText(/^VP\//)).toBeNull();
  });
});
