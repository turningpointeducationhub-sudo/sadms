import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import * as React from 'react';
import { MemoryRouter } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi } from 'vitest';

/**
 * Admin → Orders: Salesperson filter.
 *
 * The backend already supported ?salesExecutiveId= (OrderController.php),
 * already applies it server-side before pagination, and a Sales Executive's
 * own Auth::orderScope() AND-condition already wins over anything a request
 * supplies — no backend change was needed. This only adds the picker and
 * pins that it sends the right query param, resets to page 1 on change, and
 * combines correctly with Status — and that it's absent for a role that can
 * only ever see its own orders anyway.
 */

const apiGet = vi.fn();
const apiList = vi.fn();

vi.mock('@/lib/api', async () => {
  const actual = await vi.importActual<typeof import('@/lib/api')>('@/lib/api');

  return {
    ...actual,
    apiGet: (...args: unknown[]) => apiGet(...args),
    apiList: (...args: unknown[]) => apiList(...args),
  };
});

const { OrdersPage } = await import('@/pages/OrdersPage');
const { useAuth } = await import('@/store/auth');

const executiveOptions = [
  { id: 'se-amar', label: 'Amar Patil', sublabel: 'EMP001' },
  { id: 'se-priya', label: 'Priya Nair', sublabel: 'EMP002' },
];

const emptyPage = {
  data: [],
  meta: { page: 1, perPage: 25, total: 0, totalPages: 0, hasNext: false, hasPrevious: false },
};

function adminUser() {
  return {
    id: 'u1', tenantId: 't1', name: 'Admin', email: 'admin@sfa.test', phone: null,
    role: 'SUPER_ADMIN' as const, status: 'ACTIVE' as const, avatarUrl: null,
    mustChangePassword: false, salesExecutiveId: null, retailerId: null,
  };
}

function executiveUser() {
  return {
    id: 'u2', tenantId: 't1', name: 'Amar Patil', email: 'amar@sfa.test', phone: null,
    role: 'SALES_EXECUTIVE' as const, status: 'ACTIVE' as const, avatarUrl: null,
    mustChangePassword: false, salesExecutiveId: 'se-amar', retailerId: null,
  };
}

function setup(initialEntries: string[] = ['/orders']) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });

  return render(
    <QueryClientProvider client={client}>
      <MemoryRouter initialEntries={initialEntries}>
        <OrdersPage />
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

describe('OrdersPage — Salesperson filter', () => {
  beforeEach(() => {
    apiGet.mockReset();
    apiList.mockReset();
    apiGet.mockImplementation((url: string) =>
      url === '/sales-executives/options' ? Promise.resolve(executiveOptions) : Promise.resolve([]));
    apiList.mockResolvedValue(emptyPage);
  });

  it('8. dropdown is visible for Admin, listing the tenant\'s active executives', async () => {
    act(() => { useAuth.setState({ user: adminUser(), status: 'authenticated' }); });
    setup();

    const select = await screen.findByRole('combobox', { name: /filter by salesperson/i });
    expect(select).toBeInTheDocument();
    expect(await screen.findByRole('option', { name: 'Amar Patil' })).toBeInTheDocument();
    expect(screen.getByRole('option', { name: 'Priya Nair' })).toBeInTheDocument();
    expect(screen.getByRole('option', { name: 'All Salespersons' })).toBeInTheDocument();
  });

  it('9. dropdown is absent for a Sales Executive — already scoped to their own orders', async () => {
    act(() => { useAuth.setState({ user: executiveUser(), status: 'authenticated' }); });
    setup();

    await waitFor(() => expect(apiList).toHaveBeenCalled());
    expect(screen.queryByRole('combobox', { name: /filter by salesperson/i })).not.toBeInTheDocument();
    // The options endpoint is never even requested for this role.
    expect(apiGet).not.toHaveBeenCalledWith('/sales-executives/options', undefined);
  });

  it('10. selecting a Salesperson sends salesExecutiveId to /orders', async () => {
    act(() => { useAuth.setState({ user: adminUser(), status: 'authenticated' }); });
    setup();

    const select = await screen.findByRole('combobox', { name: /filter by salesperson/i });
    await screen.findByRole('option', { name: 'Amar Patil' });
    await userEvent.selectOptions(select, 'Amar Patil');

    await waitFor(() => {
      const lastCall = apiList.mock.calls.at(-1);
      expect(lastCall?.[1]).toMatchObject({ salesExecutiveId: 'se-amar' });
    });
  });

  it('11. changing the Salesperson filter resets pagination to page 1', async () => {
    act(() => { useAuth.setState({ user: adminUser(), status: 'authenticated' }); });
    setup(['/orders?page=3']);

    const select = await screen.findByRole('combobox', { name: /filter by salesperson/i });
    await screen.findByRole('option', { name: 'Priya Nair' });
    await userEvent.selectOptions(select, 'Priya Nair');

    await waitFor(() => {
      const lastCall = apiList.mock.calls.at(-1);
      expect(lastCall?.[1]).toMatchObject({ salesExecutiveId: 'se-priya', page: 1 });
    });
  });

  it('12. Status and Salesperson combine into the same request', async () => {
    act(() => { useAuth.setState({ user: adminUser(), status: 'authenticated' }); });
    setup();

    const statusSelect = await screen.findByRole('combobox', { name: /filter by status/i });
    const salespersonSelect = await screen.findByRole('combobox', { name: /filter by salesperson/i });

    await userEvent.selectOptions(salespersonSelect, 'Amar Patil');
    await userEvent.selectOptions(statusSelect, 'APPROVED');

    await waitFor(() => {
      const lastCall = apiList.mock.calls.at(-1);
      expect(lastCall?.[1]).toMatchObject({ salesExecutiveId: 'se-amar', status: 'APPROVED' });
    });
  });

  it('picking "All Salespersons" clears the filter entirely rather than sending an empty value', async () => {
    act(() => { useAuth.setState({ user: adminUser(), status: 'authenticated' }); });
    setup(['/orders?salesExecutiveId=se-amar']);

    const select = await screen.findByRole('combobox', { name: /filter by salesperson/i });
    await userEvent.selectOptions(select, 'All Salespersons');

    await waitFor(() => {
      const lastCall = apiList.mock.calls.at(-1);
      expect(lastCall?.[1]).not.toHaveProperty('salesExecutiveId');
    });
  });
});
