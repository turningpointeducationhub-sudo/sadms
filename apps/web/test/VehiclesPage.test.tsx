import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import * as React from 'react';
import { MemoryRouter } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi } from 'vitest';

/** Vehicle Master (Vehicle Planning Phase 1) — VehiclesPage.tsx. */

const apiList = vi.fn();
const apiPost = vi.fn();
const apiPatch = vi.fn();
const apiDelete = vi.fn();

vi.mock('@/lib/api', async () => {
  const actual = await vi.importActual<typeof import('@/lib/api')>('@/lib/api');

  return {
    ...actual,
    apiList: (...args: unknown[]) => apiList(...args),
    apiPost: (...args: unknown[]) => apiPost(...args),
    apiPatch: (...args: unknown[]) => apiPatch(...args),
    apiDelete: (...args: unknown[]) => apiDelete(...args),
  };
});

const { VehiclesPage } = await import('@/pages/VehiclesPage');

function vehicleRow(overrides: Record<string, unknown> = {}) {
  return {
    id: 'v1', code: 'VEH-001', registrationNumber: 'MH12AB1234', vehicleType: 'TRUCK',
    maxWeightKg: 1200, maxVolumeLtr: 800, defaultDriverName: 'Ramesh Kumar', defaultDriverPhone: '9876543210',
    notes: null, isActive: true,
    ...overrides,
  };
}

function listResult(rows: ReturnType<typeof vehicleRow>[]) {
  return {
    data: rows,
    meta: { page: 1, perPage: 25, total: rows.length, totalPages: 1, hasNext: false, hasPrevious: false },
  };
}

function setup() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });

  return render(
    <QueryClientProvider client={client}>
      <MemoryRouter initialEntries={['/vehicles']}>
        <VehiclesPage />
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

describe('VehiclesPage', () => {
  beforeEach(() => {
    apiList.mockReset();
    apiPost.mockReset();
    apiPatch.mockReset();
    apiDelete.mockReset();
    apiList.mockResolvedValue(listResult([vehicleRow()]));
  });

  it('1. renders', async () => {
    setup();

    expect(await screen.findByText('Vehicle master')).toBeInTheDocument();
  });

  it('2. list loads', async () => {
    setup();

    expect(await screen.findByText('VEH-001')).toBeInTheDocument();
    expect(screen.getByText('MH12AB1234')).toBeInTheDocument();
  });

  it('3. add form', async () => {
    const user = userEvent.setup();
    setup();
    await screen.findByText('VEH-001');

    await user.click(screen.getByRole('button', { name: /new vehicle/i }));

    // "New vehicle" also names the button that just opened this dialog — the
    // required Code field (rendered "Code*") is the unambiguous open signal.
    expect(await screen.findByLabelText('Code', { exact: false })).toHaveValue('');
    expect(screen.getByLabelText('Registration number', { exact: false })).toHaveValue('');
  });

  it('4. edit form', async () => {
    const user = userEvent.setup();
    setup();
    await screen.findByText('VEH-001');

    await user.click(screen.getByRole('button', { name: /edit veh-001/i }));

    expect(await screen.findByLabelText('Code', { exact: false })).toHaveValue('VEH-001');
    expect(screen.getByLabelText('Registration number', { exact: false })).toHaveValue('MH12AB1234');
    expect(screen.getByLabelText('Vehicle type')).toHaveValue('TRUCK');
  });

  it('5. capacity fields', async () => {
    const user = userEvent.setup();
    setup();
    await screen.findByText('VEH-001');

    await user.click(screen.getByRole('button', { name: /edit veh-001/i }));
    await screen.findByText('Edit VEH-001');

    expect(screen.getByLabelText('Max weight (KG)')).toHaveValue(1200);
    expect(screen.getByLabelText('Max volume (LTR)')).toHaveValue(800);
    // The table itself renders the same figures with their units.
    expect(screen.getByText(/1,200\.000 KG/)).toBeInTheDocument();
    expect(screen.getByText(/800\.000 L/)).toBeInTheDocument();
  });

  it('6. default driver fields', async () => {
    const user = userEvent.setup();
    setup();
    await screen.findByText('VEH-001');

    await user.click(screen.getByRole('button', { name: /edit veh-001/i }));
    await screen.findByText('Edit VEH-001');

    expect(screen.getByLabelText('Default driver name')).toHaveValue('Ramesh Kumar');
    expect(screen.getByLabelText('Default driver phone')).toHaveValue('9876543210');
  });

  it('7. active state', async () => {
    apiList.mockResolvedValue(listResult([
      vehicleRow({ id: 'v1', code: 'VEH-ACTIVE', isActive: true }),
      vehicleRow({ id: 'v2', code: 'VEH-OFF', registrationNumber: 'KA05XY1111', isActive: false }),
    ]));
    setup();
    await screen.findByText('VEH-ACTIVE');

    // 'Active'/'Inactive' also appear as <option> values in the status
    // filter — scope to the table itself, like PaymentCollectionSummaryPage's
    // equivalent filter-vs-cell collision.
    const table = within(document.querySelector('table')!);
    expect(table.getByText('Active')).toBeInTheDocument();
    expect(table.getByText('Inactive')).toBeInTheDocument();
  });

  it('8. validation — an invalid driver phone is rejected client-side before any request', async () => {
    const user = userEvent.setup();
    setup();
    await screen.findByText('VEH-001');

    await user.click(screen.getByRole('button', { name: /new vehicle/i }));
    await screen.findByLabelText('Code', { exact: false });

    await user.type(screen.getByLabelText('Code', { exact: false }), 'VEH-NEW');
    await user.type(screen.getByLabelText('Registration number', { exact: false }), 'MH12ZZ9999');
    await user.type(screen.getByLabelText('Default driver phone'), '12345');
    await user.click(screen.getByRole('button', { name: /create vehicle/i }));

    expect(await screen.findByText(/exactly 10 digits/i)).toBeInTheDocument();
    expect(apiPost).not.toHaveBeenCalled();
  });

  it('9. delete action sends the row\'s id', async () => {
    const user = userEvent.setup();
    apiDelete.mockResolvedValue(undefined);
    setup();
    await screen.findByText('VEH-001');

    await user.click(screen.getByRole('button', { name: /delete veh-001/i }));
    expect(await screen.findByText('Delete vehicle?')).toBeInTheDocument();

    await user.click(screen.getByRole('button', { name: /^delete$/i }));

    expect(apiDelete).toHaveBeenCalledWith('/vehicles/v1', undefined);
  });

  it('10. an API error is shown rather than a blank table', async () => {
    apiList.mockRejectedValue(new Error('Cannot reach the server.'));
    setup();

    expect(await screen.findByText(/cannot reach the server/i)).toBeInTheDocument();
  });

  it('11. loading state is shown before data arrives', async () => {
    apiList.mockImplementation(() => new Promise(() => {}));
    setup();

    expect(await screen.findByText('Vehicle master')).toBeInTheDocument();
    expect(document.querySelector('.animate-pulse, .animate-spin')).toBeTruthy();
  });

  it('12. empty state is shown when no vehicles exist', async () => {
    apiList.mockResolvedValue(listResult([]));
    setup();

    expect(await screen.findByText('No vehicles found')).toBeInTheDocument();
  });
});
