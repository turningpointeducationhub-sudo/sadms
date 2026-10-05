import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import * as React from 'react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

/** P21 — Order Detail: driver outcomes for Admin / Sales Executive, cheque clearance for Admin only. */

const apiGet = vi.fn();
const apiPost = vi.fn();
vi.mock('@/lib/api', async () => {
  const actual = await vi.importActual<typeof import('@/lib/api')>('@/lib/api');
  return { ...actual, apiGet: (...a: unknown[]) => apiGet(...a), apiPost: (...a: unknown[]) => apiPost(...a) };
});
vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() } }));

const { DeliveryOutcomesSection } = await import('@/components/orders/DeliveryOutcomesSection');

const collection = {
  id: 'c1', method: 'CHEQUE', amount: 200, status: 'CHEQUE_PENDING', reference: '445566', chequeBank: 'Synthetic Bank', chequeDate: '2026-10-02',
  paymentId: null, acceptedValue: 300, unacceptedValue: 100, deliveredValueToDate: 300, collectibleAmount: 300,
  invoiceOutstandingBefore: 400, invoiceOutstandingAfter: 400, recordedAt: '2026-10-02 09:30:00.000', resolvedAt: null, resolvedByName: null, resolutionNote: null,
};
const view = {
  orderId: 'o1', deliveryProgress: 'PARTIAL', invoiceNumber: 'INV/1', billedAmount: 400, invoiceOutstanding: 400, pendingCheques: 200,
  creditNotes: [],
  itemSummary: [{ orderItemId: 'oi1', productName: 'Tea', sku: 'TEA', unit: 'PCS', orderedQty: 4, deliveredQty: 3, closedQty: 0, returnedQty: 0, pendingReturnQty: 1, openQty: 1 }],
  attempts: [
    { eventId: 'e0', eventType: 'SKIPPED', outcome: 'SKIPPED', reason: 'SHOP_CLOSED', notes: null, recipientName: null, recordedAt: '2026-10-01 09:00:00.000', driverName: 'Driver A', planId: 'p0', planNumber: 'VP/0', items: [], collection: null },
    { eventId: 'e1', eventType: 'DELIVERED', outcome: 'PARTIAL', reason: 'GOODS_DAMAGED', notes: 'one box torn', recipientName: 'Owner', recordedAt: '2026-10-02 09:30:00.000', driverName: 'Driver A', planId: 'p1', planNumber: 'VP/1',
      items: [{ orderItemId: 'oi1', productName: 'Tea', sku: 'TEA', unit: 'PCS', orderedQty: 4, acceptedQty: 3, notAcceptedQty: 1, notAcceptedReason: 'Goods damaged', returnStatus: 'PENDING_RETURN' }],
      collection },
  ],
};

function setup(canManageCheques: boolean) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(<QueryClientProvider client={client}><DeliveryOutcomesSection orderId="o1" canManageCheques={canManageCheques} /></QueryClientProvider>);
}

beforeEach(() => { apiGet.mockReset(); apiPost.mockReset(); });

describe('DeliveryOutcomesSection', () => {
  it('renders nothing before any driver attempt (or when the endpoint is unavailable)', async () => {
    apiGet.mockResolvedValue({ ...view, attempts: [] });
    const { container } = setup(true);
    await waitFor(() => expect(apiGet).toHaveBeenCalledWith('/orders/o1/delivery-outcomes'));
    expect(container).toBeEmptyDOMElement();
  });

  it('shows outcome, reason, driver, quantities, return state and the payment with its clearance status', async () => {
    apiGet.mockResolvedValue(view);
    setup(false);
    expect(await screen.findByText('Partial delivery')).toBeInTheDocument();
    expect(screen.getByText('Skipped (older app)')).toBeInTheDocument();
    expect(screen.getByText(/one box torn/)).toBeInTheDocument();
    expect(screen.getAllByText(/Driver A · VP\/1/).length).toBe(1);
    expect(screen.getByText(/pending return to godown/)).toBeInTheDocument();
    expect(screen.getByText('Cheque received — not cleared')).toBeInTheDocument();
    expect(screen.getByText(/No\. 445566 · Synthetic Bank/)).toBeInTheDocument();
    expect(screen.getByText('INV/1')).toBeInTheDocument();
    // Sales Executive: read-only
    expect(screen.queryByRole('button', { name: /mark cleared/i })).toBeNull();
  });

  it('admin marks a pending cheque cleared with a date', async () => {
    const user = userEvent.setup();
    apiGet.mockResolvedValue(view);
    apiPost.mockResolvedValue({ ...collection, status: 'CHEQUE_CLEARED' });
    setup(true);
    await user.click(await screen.findByRole('button', { name: /mark cleared/i }));
    await user.click(screen.getByRole('button', { name: /confirm cleared/i }));
    await waitFor(() => expect(apiPost).toHaveBeenCalledTimes(1));
    expect(apiPost.mock.calls[0][0]).toBe('/orders/o1/delivery-collections/c1/clear');
    expect(apiPost.mock.calls[0][1]).toMatchObject({ clearedOn: expect.stringMatching(/^\d{4}-\d{2}-\d{2}$/) });
  });

  it('admin marks a cheque bounced only with a reason', async () => {
    const user = userEvent.setup();
    apiGet.mockResolvedValue(view);
    apiPost.mockResolvedValue({ ...collection, status: 'CHEQUE_BOUNCED' });
    setup(true);
    await user.click(await screen.findByRole('button', { name: /mark bounced/i }));
    const confirm = screen.getByRole('button', { name: /confirm bounced/i });
    expect(confirm).toBeDisabled();
    await user.type(screen.getByLabelText(/reason/i), 'Insufficient funds');
    await user.click(confirm);
    await waitFor(() => expect(apiPost).toHaveBeenCalledWith('/orders/o1/delivery-collections/c1/bounce', { reason: 'Insufficient funds' }));
  });

  it('a reversed Cash/UPI payment shows "Reversed" (from the linked payment) and keeps the original history', async () => {
    apiGet.mockResolvedValue({ ...view, attempts: [{ ...view.attempts[1], collection: { ...collection, method: 'CASH', status: 'RECORDED', paymentId: 'pay1', paymentReversedAt: '2026-10-02 10:00:00.000', paymentReversalReason: 'entered twice' } }] });
    setup(true);
    expect(await screen.findByText('Reversed')).toBeInTheDocument();
    expect(screen.queryByText('Recorded as received')).toBeNull();
    expect(screen.getByText(/payment reversed .* entered twice\. originally recorded as recorded as received; kept for history/i)).toBeInTheDocument();
  });
});
