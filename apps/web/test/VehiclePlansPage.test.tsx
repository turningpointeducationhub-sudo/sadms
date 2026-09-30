import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import * as React from 'react';
import { MemoryRouter } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi } from 'vitest';

/** Vehicle Plans list — Vehicle Planning Phase 3. */

const apiList = vi.fn();
vi.mock('@/lib/api', async () => {
  const actual = await vi.importActual<typeof import('@/lib/api')>('@/lib/api');
  return { ...actual, apiList: (...args: unknown[]) => apiList(...args) };
});

const { VehiclePlansPage } = await import('@/pages/VehiclePlansPage');

function planRow(overrides: Record<string, unknown> = {}) {
  return {
    planId: 'p1', planNumber: 'VP/2026-27/00001', planDate: '2026-09-10T00:00:00.000Z',
    vehicleId: 'v1', registrationNumber: 'MH12AB1234', driverName: 'Ramesh',
    primaryRouteName: 'Route One', primaryAreaName: 'North Zone', status: 'DRAFT',
    orderCount: 3, retailerCount: 2, totalValue: 5000, totalWeightKg: 120, totalVolumeLtr: 40,
    createdAt: '2026-09-01T10:00:00.000Z',
    // Vehicle Planning Phase 6C
    deliveryProgress: { totalOrders: 0, delivered: 0, pending: 0, exceptions: 0, cancelled: 0, totalStops: 0, stopsArrived: 0 },
    ...overrides,
  };
}

function listResult(rows: ReturnType<typeof planRow>[]) {
  return { data: rows, meta: { page: 1, perPage: 25, total: rows.length, totalPages: 1, hasNext: false, hasPrevious: false } };
}

function setup() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(
    <QueryClientProvider client={client}>
      <MemoryRouter initialEntries={['/vehicle-plans']}>
        <VehiclePlansPage />
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

describe('VehiclePlansPage', () => {
  beforeEach(() => {
    apiList.mockReset();
    apiList.mockResolvedValue(listResult([planRow()]));
  });

  it('1. list renders', async () => {
    setup();
    expect(await screen.findByText('Vehicle Plans')).toBeInTheDocument();
    expect(await screen.findByText('VP/2026-27/00001')).toBeInTheDocument();
  });

  it('2. filters send the expected params', async () => {
    const user = userEvent.setup();
    setup();
    await screen.findByText('VP/2026-27/00001');

    await user.selectOptions(screen.getByLabelText(/filter by status/i), 'PLANNED');

    await vi.waitFor(() => {
      const lastCall = apiList.mock.calls.filter((c) => c[0] === '/vehicle-plans').at(-1);
      expect(lastCall?.[1]).toMatchObject({ status: 'PLANNED' });
    });
  });

  it('3. pagination sends the selected page', async () => {
    apiList.mockResolvedValue({
      data: [planRow()],
      meta: { page: 1, perPage: 25, total: 60, totalPages: 3, hasNext: true, hasPrevious: false },
    });
    const user = userEvent.setup();
    setup();
    await screen.findByText('VP/2026-27/00001');

    await user.click(screen.getByRole('button', { name: /next page/i }));

    await vi.waitFor(() => {
      const lastCall = apiList.mock.calls.filter((c) => c[0] === '/vehicle-plans').at(-1);
      expect(lastCall?.[1]).toMatchObject({ page: '2' });
    });
  });

  it('4. status badges render for DRAFT/PLANNED/CANCELLED', async () => {
    apiList.mockResolvedValue(listResult([
      planRow({ planId: 'p1', planNumber: 'VP/1', status: 'DRAFT' }),
      planRow({ planId: 'p2', planNumber: 'VP/2', status: 'PLANNED' }),
      planRow({ planId: 'p3', planNumber: 'VP/3', status: 'CANCELLED' }),
    ]));
    setup();

    expect(await screen.findByText('DRAFT')).toBeInTheDocument();
    expect(screen.getByText('PLANNED')).toBeInTheDocument();
    expect(screen.getByText('CANCELLED')).toBeInTheDocument();
  });

  it('5. empty state is shown when there are no plans', async () => {
    apiList.mockResolvedValue(listResult([]));
    setup();

    expect(await screen.findByText('No vehicle plans yet')).toBeInTheDocument();
  });

  // ---- Delivery Progress column — Vehicle Planning Phase 6C ---------------

  it('6. a plan with delivery activity shows delivered/exception/pending badges', async () => {
    apiList.mockResolvedValue(listResult([
      planRow({ deliveryProgress: { totalOrders: 6, delivered: 3, pending: 2, exceptions: 1, cancelled: 0, totalStops: 4, stopsArrived: 2 } }),
    ]));
    setup();

    expect(await screen.findByText('3 delivered')).toBeInTheDocument();
    expect(screen.getByText('1 exception')).toBeInTheDocument();
    expect(screen.getByText('2 pending')).toBeInTheDocument();
  });

  it('7. a plan with zero orders shows a plain dash, not zeroed-out badges', async () => {
    apiList.mockResolvedValue(listResult([planRow({ deliveryProgress: { totalOrders: 0, delivered: 0, pending: 0, exceptions: 0, cancelled: 0, totalStops: 0, stopsArrived: 0 } })]));
    setup();

    await screen.findByText('VP/2026-27/00001');
    expect(screen.queryByText(/delivered|exception|pending/)).not.toBeInTheDocument();
  });

  it('8. existing pagination, search, filters and other aggregate columns are unaffected by the new column', async () => {
    apiList.mockResolvedValue(listResult([planRow({ orderCount: 3, retailerCount: 2, totalValue: 5000 })]));
    setup();

    await screen.findByText('VP/2026-27/00001');
    expect(screen.getByLabelText(/search vehicle plans/i)).toBeInTheDocument();
    expect(screen.getByLabelText(/filter by status/i)).toBeInTheDocument();
    expect(screen.getByText('3')).toBeInTheDocument();
    expect(screen.getByText('2')).toBeInTheDocument();
  });
});
