import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import * as React from 'react';
import { MemoryRouter } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi } from 'vitest';

/** Admin → Orders: POD status column — Vehicle Planning Phase 6E3B. */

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

const fetchAdminPodEvidenceByOrder = vi.fn();
const fetchEvidenceImageUrl = vi.fn();
vi.mock('@/lib/podEvidenceApi', () => ({
  fetchAdminPodEvidenceByOrder: (...args: unknown[]) => fetchAdminPodEvidenceByOrder(...args),
  fetchEvidenceImageUrl: (...args: unknown[]) => fetchEvidenceImageUrl(...args),
}));

const { OrdersPage } = await import('@/pages/OrdersPage');
const { useAuth } = await import('@/store/auth');

function adminUser() {
  return {
    id: 'u1', tenantId: 't1', name: 'Admin', email: 'admin@sfa.test', phone: null,
    role: 'SUPER_ADMIN' as const, status: 'ACTIVE' as const, avatarUrl: null,
    mustChangePassword: false, salesExecutiveId: null, retailerId: null,
  };
}

function executiveUser() {
  return {
    id: 'u2', tenantId: 't1', name: 'Exec', email: 'exec@sfa.test', phone: null,
    role: 'SALES_EXECUTIVE' as const, status: 'ACTIVE' as const, avatarUrl: null,
    mustChangePassword: false, salesExecutiveId: 'se1', retailerId: null,
  };
}

function orderRow(overrides: Record<string, unknown> = {}) {
  return {
    id: 'ord-1', orderNumber: 'SO/2026-27/00001', status: 'DELIVERED',
    source: 'ADMIN', orderDate: '2026-09-01T10:00:00.000Z',
    totalAmount: 2490.4, totalWeightKg: 10, totalVolumeLtr: 0, itemCount: 2,
    paymentStatus: 'PAID', paidAmount: 2490.4, balance: 0,
    retailer: { id: 'r1', code: 'RTL001', shopName: 'Test Shop' },
    salesExecutive: null, invoice: null, hasPendingRateRequest: false,
    podStatus: 'COMPLETE',
    ...overrides,
  };
}

function setup() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });

  return render(
    <QueryClientProvider client={client}>
      <MemoryRouter initialEntries={['/orders']}>
        <OrdersPage />
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

function mockList(rows: ReturnType<typeof orderRow>[]) {
  apiList.mockResolvedValue({
    data: rows,
    meta: { page: 1, perPage: 25, total: rows.length, totalPages: 1, hasNext: false, hasPrevious: false },
  });
}

describe('OrdersPage — POD column (Vehicle Planning Phase 6E3B)', () => {
  beforeEach(() => {
    apiGet.mockReset();
    apiList.mockReset();
    apiGet.mockResolvedValue([]);
    fetchAdminPodEvidenceByOrder.mockReset();
    fetchEvidenceImageUrl.mockReset();
    act(() => { useAuth.setState({ user: adminUser(), status: 'authenticated' }); });
  });

  it('1. a Delivered order with podStatus COMPLETE shows the "POD Complete" badge', async () => {
    mockList([orderRow({ podStatus: 'COMPLETE' })]);
    setup();

    expect(await screen.findByText('POD Complete')).toBeInTheDocument();
  });

  it('2. a Delivered order with podStatus PARTIAL shows the "POD Partial" badge', async () => {
    mockList([orderRow({ podStatus: 'PARTIAL' })]);
    setup();

    expect(await screen.findByText('POD Partial')).toBeInTheDocument();
  });

  it('3. a Delivered order with podStatus MISSING shows the "Missing POD" badge', async () => {
    mockList([orderRow({ podStatus: 'MISSING' })]);
    setup();

    expect(await screen.findByText('Missing POD')).toBeInTheDocument();
  });

  it('4. a non-Delivered order (podStatus NOT_APPLICABLE) shows a dash, not a badge', async () => {
    mockList([orderRow({ status: 'APPROVED', podStatus: 'NOT_APPLICABLE' })]);
    setup();

    await screen.findByText('SO/2026-27/00001');
    expect(screen.queryByText(/^POD /)).not.toBeInTheDocument();
    expect(screen.queryByText('Missing POD')).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /view proof of delivery/i })).not.toBeInTheDocument();
  });

  it('5. a row with no podStatus at all (defensive: key absent) shows a dash, never crashes', async () => {
    const row = orderRow({ podStatus: undefined });
    delete (row as Record<string, unknown>).podStatus;
    mockList([row]);
    setup();

    await screen.findByText('SO/2026-27/00001');
    expect(screen.queryByRole('button', { name: /view proof of delivery/i })).not.toBeInTheDocument();
  });

  it('6. a non-Admin user sees no POD column at all, even when the row somehow carries podStatus', async () => {
    act(() => { useAuth.setState({ user: executiveUser(), status: 'authenticated' }); });
    mockList([orderRow({ podStatus: 'COMPLETE' })]);
    setup();

    await screen.findByText('SO/2026-27/00001');
    expect(screen.queryByText('POD Complete')).not.toBeInTheDocument();
    expect(screen.queryByText('POD')).not.toBeInTheDocument();
  });

  it('7. clicking the POD badge opens the viewer, fetching by orderId alone (no plan required)', async () => {
    const user = userEvent.setup();
    mockList([orderRow({ podStatus: 'COMPLETE' })]);
    fetchAdminPodEvidenceByOrder.mockResolvedValue({
      orderId: 'ord-1', orderNumber: 'SO/2026-27/00001', orderStatus: 'DELIVERED',
      retailer: { id: 'r1', name: 'Test Shop', code: 'RTL001' }, podStatus: 'COMPLETE',
      events: [{
        eventId: 'ev1', eventType: 'DELIVERED', occurredAt: '2026-09-08T10:00:00.000Z',
        driverName: 'Suresh Kumar', driverCode: 'DRV-1', recipientName: 'Shop Owner', notes: null, failureReason: null,
        photoExceptionFlag: false, photoExceptionReason: null, signatureExceptionFlag: false, signatureExceptionReason: null,
        planNumber: 'VP/2026-27/00007',
      }],
      evidence: [],
    });
    setup();

    await user.click(await screen.findByRole('button', { name: /view proof of delivery for so\/2026-27\/00001/i }));

    const dialog = await screen.findByRole('dialog');
    expect(within(dialog).getByText(/proof of delivery — so\/2026-27\/00001/i)).toBeInTheDocument();
    expect(fetchAdminPodEvidenceByOrder).toHaveBeenCalledWith('ord-1');
    expect(within(dialog).getByText('VP/2026-27/00007')).toBeInTheDocument();
  });

  it('8. no extra per-row POD API call — the badge itself never fetches until clicked', async () => {
    mockList([orderRow({ podStatus: 'COMPLETE' }), orderRow({ id: 'ord-2', orderNumber: 'SO/2026-27/00002', podStatus: 'MISSING' })]);
    setup();

    await screen.findByText('SO/2026-27/00001');
    await waitFor(() => expect(fetchAdminPodEvidenceByOrder).not.toHaveBeenCalled());
    const orderCalls = apiList.mock.calls.filter((call) => call[0] === '/orders');
    expect(orderCalls).toHaveLength(1);
  });
});
