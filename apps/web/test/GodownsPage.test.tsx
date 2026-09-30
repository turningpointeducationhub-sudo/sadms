import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import * as React from 'react';
import { MemoryRouter } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi } from 'vitest';

/** Godown / Dispatch Location Master — Vehicle Planning Phase 5E — GodownsPage.tsx. */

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

vi.mock('sonner', () => ({
  toast: { success: vi.fn(), error: vi.fn() },
}));

const { GodownsPage } = await import('@/pages/GodownsPage');

function godownRow(overrides: Record<string, unknown> = {}) {
  return {
    id: 'gd1', code: 'GDN-1', name: 'Main Warehouse', address: '1 Depot Road',
    latitude: 18.52, longitude: 73.85, isDefault: true, isActive: true, notes: null,
    createdAt: '2026-09-01T10:00:00.000Z', updatedAt: '2026-09-01T10:00:00.000Z',
    ...overrides,
  };
}

function listResult(rows: ReturnType<typeof godownRow>[]) {
  return {
    data: rows,
    meta: { page: 1, perPage: 25, total: rows.length, totalPages: 1, hasNext: false, hasPrevious: false },
  };
}

function setup() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });

  return render(
    <QueryClientProvider client={client}>
      <MemoryRouter initialEntries={['/godowns']}>
        <GodownsPage />
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

describe('GodownsPage', () => {
  beforeEach(() => {
    apiList.mockReset();
    apiPost.mockReset();
    apiPatch.mockReset();
    apiDelete.mockReset();
    apiList.mockResolvedValue(listResult([godownRow()]));
  });

  it('1. page renders', async () => {
    setup();
    expect(await screen.findByText('Godown master')).toBeInTheDocument();
  });

  it('2. list loads', async () => {
    setup();
    expect(await screen.findByText('GDN-1')).toBeInTheDocument();
    expect(screen.getByText('Main Warehouse', { exact: false })).toBeInTheDocument();
    expect(screen.getByText('1 Depot Road')).toBeInTheDocument();
  });

  it('3. the default badge renders on the default godown only', async () => {
    apiList.mockResolvedValue(listResult([
      godownRow({ id: 'gd1', code: 'GDN-1', isDefault: true }),
      godownRow({ id: 'gd2', code: 'GDN-2', name: 'Secondary', isDefault: false }),
    ]));
    setup();
    await screen.findByText('GDN-1');

    expect(screen.getByText('Default')).toBeInTheDocument();
  });

  it('4. create form submits code/name/address', async () => {
    apiPost.mockResolvedValue(godownRow());
    const user = userEvent.setup();
    setup();
    await screen.findByText('GDN-1');

    await user.click(screen.getByRole('button', { name: /new godown/i }));
    await screen.findByLabelText('Code', { exact: false });

    await user.type(screen.getByLabelText('Code', { exact: false }), 'GDN-2');
    await user.type(screen.getByLabelText('Name', { exact: false }), 'Secondary Godown');
    await user.click(screen.getByRole('button', { name: /create godown/i }));

    expect(apiPost).toHaveBeenCalledWith('/godowns', expect.objectContaining({
      code: 'GDN-2', name: 'Secondary Godown',
    }));
  });

  it('5. GPS is optional — a create submission with blank latitude/longitude sends null, not 0', async () => {
    apiPost.mockResolvedValue(godownRow());
    const user = userEvent.setup();
    setup();
    await screen.findByText('GDN-1');

    await user.click(screen.getByRole('button', { name: /new godown/i }));
    await screen.findByLabelText('Code', { exact: false });

    await user.type(screen.getByLabelText('Code', { exact: false }), 'GDN-3');
    await user.type(screen.getByLabelText('Name', { exact: false }), 'No GPS Yet');
    await user.click(screen.getByRole('button', { name: /create godown/i }));

    expect(apiPost).toHaveBeenCalledWith('/godowns', expect.objectContaining({
      latitude: null, longitude: null,
    }));
  });

  it('6. edit form pre-fills existing values, including GPS', async () => {
    const user = userEvent.setup();
    setup();
    await screen.findByText('GDN-1');

    await user.click(screen.getByRole('button', { name: /edit gdn-1/i }));

    expect(await screen.findByLabelText('Code', { exact: false })).toHaveValue('GDN-1');
    expect(screen.getByLabelText('Name', { exact: false })).toHaveValue('Main Warehouse');
    expect(screen.getByLabelText(/latitude/i)).toHaveValue(18.52);
    expect(screen.getByLabelText(/longitude/i)).toHaveValue(73.85);
  });

  it('7. deactivate (delete) action sends the row\'s id', async () => {
    const user = userEvent.setup();
    apiDelete.mockResolvedValue(undefined);
    setup();
    await screen.findByText('GDN-1');

    await user.click(screen.getByRole('button', { name: /delete gdn-1/i }));
    expect(await screen.findByText('Delete godown?')).toBeInTheDocument();

    await user.click(screen.getByRole('button', { name: /^delete$/i }));

    expect(apiDelete).toHaveBeenCalledWith('/godowns/gd1', undefined);
  });

  it('8. GPS badge shows "Located" or "Not captured" per row', async () => {
    apiList.mockResolvedValue(listResult([
      godownRow({ id: 'gd1', code: 'GDN-1', latitude: 18.52, longitude: 73.85 }),
      godownRow({ id: 'gd2', code: 'GDN-2', name: 'No GPS', latitude: null, longitude: null }),
    ]));
    setup();
    await screen.findByText('GDN-1');

    const table = within(document.querySelector('table')!);
    expect(table.getByText('Located')).toBeInTheDocument();
    expect(table.getByText('Not captured')).toBeInTheDocument();
  });

  it('9. active/inactive status renders per row', async () => {
    apiList.mockResolvedValue(listResult([
      godownRow({ id: 'gd1', code: 'GDN-ACTIVE', isActive: true }),
      godownRow({ id: 'gd2', code: 'GDN-OFF', isActive: false }),
    ]));
    setup();
    await screen.findByText('GDN-ACTIVE');

    const table = within(document.querySelector('table')!);
    expect(table.getByText('Active')).toBeInTheDocument();
    expect(table.getByText('Inactive')).toBeInTheDocument();
  });

  it('10. empty state is shown when no godowns exist', async () => {
    apiList.mockResolvedValue(listResult([]));
    setup();

    expect(await screen.findByText('No godowns found')).toBeInTheDocument();
  });

  it('11. an API error is shown rather than a blank table', async () => {
    apiList.mockRejectedValue(new Error('Cannot reach the server.'));
    setup();

    expect(await screen.findByText(/cannot reach the server/i)).toBeInTheDocument();
  });

  it('12. the isDefault checkbox is included in the create payload when checked', async () => {
    apiPost.mockResolvedValue(godownRow());
    const user = userEvent.setup();
    setup();
    await screen.findByText('GDN-1');

    await user.click(screen.getByRole('button', { name: /new godown/i }));
    await screen.findByLabelText('Code', { exact: false });

    await user.type(screen.getByLabelText('Code', { exact: false }), 'GDN-4');
    await user.type(screen.getByLabelText('Name', { exact: false }), 'New Default');
    await user.click(screen.getByLabelText(/default godown/i));
    await user.click(screen.getByRole('button', { name: /create godown/i }));

    expect(apiPost).toHaveBeenCalledWith('/godowns', expect.objectContaining({ isDefault: true }));
  });
});
