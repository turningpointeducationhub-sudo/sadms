import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import * as React from 'react';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi } from 'vitest';

/** Driver Dashboard — Vehicle Planning Phase 5D. */

const apiGet = vi.fn();
vi.mock('@/lib/api', async () => {
  const actual = await vi.importActual<typeof import('@/lib/api')>('@/lib/api');
  return { ...actual, apiGet: (...args: unknown[]) => apiGet(...args) };
});

const { DriverDashboardPage } = await import('@/pages/DriverDashboardPage');
const { useAuth } = await import('@/store/auth');

function trip(overrides: Record<string, unknown> = {}) {
  return {
    id: 'p1', planNumber: 'VP/2026-27/00001', planDate: '2026-09-10', status: 'DISPATCHED',
    vehicleRegistrationNumber: 'MH12AB1234', vehicleType: 'TRUCK',
    driverName: 'Suresh Kumar', driverPhone: '9876543210',
    routeName: 'Route One', areaName: 'North Zone',
    stopCount: 2, stopsWithGps: 2, stopsMissingGps: 0, orderCount: 3, totalValue: 5000,
    ...overrides,
  };
}

function setup(navigateTo = '/driver') {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(
    <QueryClientProvider client={client}>
      <MemoryRouter initialEntries={[navigateTo]}>
        <Routes>
          <Route path="/driver" element={<DriverDashboardPage />} />
          <Route path="/my-deliveries/:id" element={<div>PLAN_DETAIL_PAGE</div>} />
        </Routes>
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

describe('DriverDashboardPage', () => {
  beforeEach(() => {
    apiGet.mockReset();
    useAuth.setState({ user: { id: 'u1', tenantId: 't1', name: 'Suresh Kumar', email: null, phone: '9876543210', role: 'DRIVER', status: 'ACTIVE', avatarUrl: null, mustChangePassword: false, salesExecutiveId: null, retailerId: null, driverId: 'drv1' } as never });
  });

  it('1. renders driver dashboard with a greeting', async () => {
    apiGet.mockResolvedValue([]);
    setup();
    expect(await screen.findByText(/Hi, Suresh Kumar/)).toBeInTheDocument();
  });

  it('2. no assigned trips shows an empty state', async () => {
    apiGet.mockResolvedValue([]);
    setup();
    expect(await screen.findByText('No deliveries assigned')).toBeInTheDocument();
  });

  it('3. one assigned trip renders one trip card', async () => {
    apiGet.mockResolvedValue([trip()]);
    setup();
    expect(await screen.findByText('VP/2026-27/00001')).toBeInTheDocument();
    expect(screen.getByText('MH12AB1234')).toBeInTheDocument();
  });

  it('4. multiple assigned trips render multiple cards', async () => {
    apiGet.mockResolvedValue([trip({ id: 'p1', planNumber: 'VP/2026-27/00001' }), trip({ id: 'p2', planNumber: 'VP/2026-27/00002' })]);
    setup();
    expect(await screen.findByText('VP/2026-27/00001')).toBeInTheDocument();
    expect(screen.getByText('VP/2026-27/00002')).toBeInTheDocument();
  });

  it('5a. shows a loading state before data arrives', () => {
    apiGet.mockImplementation(() => new Promise(() => {}));
    setup();
    expect(screen.getByText(/loading your deliveries/i)).toBeInTheDocument();
  });

  it('5b. shows an error state with retry on failure', async () => {
    apiGet.mockRejectedValue(new Error('Network error'));
    setup();
    expect(await screen.findByText(/network error/i)).toBeInTheDocument();
  });

  it('6. a DISPATCHED trip from a prior day is still shown (no date-based hiding)', async () => {
    apiGet.mockResolvedValue([trip({ planDate: '2020-01-01' })]);
    setup();
    expect(await screen.findByText('VP/2026-27/00001')).toBeInTheDocument();
  });

  it('7. tapping View Route navigates to the plan detail page', async () => {
    const user = userEvent.setup();
    apiGet.mockResolvedValue([trip()]);
    setup();
    await screen.findByText('VP/2026-27/00001');
    await user.click(screen.getByRole('button', { name: /view route/i }));
    expect(await screen.findByText('PLAN_DETAIL_PAGE')).toBeInTheDocument();
  });

  it('16. a PLANNED trip is labelled Upcoming / Not Dispatched', async () => {
    apiGet.mockResolvedValue([trip({ status: 'PLANNED' })]);
    setup();
    expect(await screen.findByText(/upcoming.*not dispatched/i)).toBeInTheDocument();
  });

  it('17. a DISPATCHED trip is labelled Ready for Delivery', async () => {
    apiGet.mockResolvedValue([trip({ status: 'DISPATCHED' })]);
    setup();
    expect(await screen.findByText(/ready for delivery/i)).toBeInTheDocument();
  });

  it('19. no fabricated distance/ETA/progress text anywhere on the dashboard', async () => {
    apiGet.mockResolvedValue([trip()]);
    setup();
    await screen.findByText('VP/2026-27/00001');
    expect(screen.queryByText(/km away|eta|minutes away|% complete|stops remaining|stops completed/i)).toBeNull();
  });

  it('28. no admin sales dashboard cards (revenue/lifetime figures) appear', async () => {
    apiGet.mockResolvedValue([trip()]);
    setup();
    await screen.findByText('VP/2026-27/00001');
    expect(screen.queryByText(/lifetime revenue|today's sales|total revenue/i)).toBeNull();
  });
});
