import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import * as React from 'react';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi } from 'vitest';

// P28b — the dispatched-order cancellation guard on the order screen: never offer a cancel the server refuses, and
// require the physical-return confirmation exactly when the server does (legacy trips completed before P28b).
const apiGet = vi.fn();
const apiPost = vi.fn();
vi.mock('@/lib/api', async () => {
  const actual = await vi.importActual<typeof import('@/lib/api')>('@/lib/api');
  return { ...actual, apiGet: (...args: unknown[]) => apiGet(...args), apiPost: (...args: unknown[]) => apiPost(...args) };
});
vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() } }));
const { OrderDetailPage } = await import('@/pages/OrderDetailPage');
const { useAuth } = await import('@/store/auth');

const baseOrder = {
  id: 'o1', orderNumber: 'SO/2026-27/00001', status: 'DISPATCHED' as const, source: 'SALES_EXECUTIVE',
  orderDate: '2026-09-01T10:00:00Z', notes: null, cancelReason: null,
  subtotal: 300, discountAmount: 0, taxableAmount: 300, cgstAmount: 0, sgstAmount: 0, igstAmount: 0, cessAmount: 0, roundOff: 0,
  totalAmount: 300, totalWeightKg: 3, totalVolumeLtr: 0, totalQuantity: 3, paidAmount: 0, balance: 300, paymentStatus: 'UNPAID',
  retailer: { id: 'r1', code: 'R1', shopName: 'Synthetic Shop', phone: null, gstin: null },
  salesExecutive: { employeeCode: 'SE1', user: { name: 'Synthetic Exec' } }, placedBy: { name: 'Synthetic Exec' },
  deliveryAddress: null, items: [], statusHistory: [], invoice: null, hasPendingRateRequest: false,
};

function setup(order: Record<string, unknown>) {
  // Shown as a Sales Executive so only the order header renders (the guard UI is role-independent; the server
  // decides who may cancel).
  useAuth.setState({ status: 'authenticated', user: { id: 'u1', name: 'Synthetic', role: 'SALES_EXECUTIVE' } as never });
  apiGet.mockReset(); apiGet.mockImplementation((url: string) => Promise.resolve(
    url === '/orders/o1' ? order
      : url === '/orders/o1/payments' ? { orderTotal: 300, received: 0, balance: 300, paymentStatus: 'UNPAID', payments: [] }
        : url.endsWith('/rate-requests') ? { requests: [] } : []));
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(<QueryClientProvider client={client}><MemoryRouter initialEntries={['/orders/o1']}>
    <Routes><Route path="/orders/:id" element={<OrderDetailPage />} /></Routes></MemoryRouter></QueryClientProvider>);
}

describe('P28b — order screen cancellation guard', () => {
  beforeEach(() => { apiPost.mockReset(); });

  it('REFUSED: no Cancel button, the reason is shown', async () => {
    setup({ ...baseOrder, allowedTransitions: ['OUT_FOR_DELIVERY'],
      cancellation: { mode: 'REFUSED', message: 'Goods for this order are out on trip VP/1. Complete the trip, receive the goods …' } });
    expect(await screen.findByText(/Cancel is not available: Goods for this order are out on trip VP\/1/)).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /^cancel$/i })).toBeNull();
  });

  it('LEGACY_CONFIRM: lists what is restored; Cancel order needs a reason AND the counted-goods box, then sends both', async () => {
    const user = userEvent.setup();
    apiPost.mockResolvedValue({});
    setup({ ...baseOrder, allowedTransitions: ['OUT_FOR_DELIVERY', 'CANCELLED'],
      cancellation: { mode: 'LEGACY_CONFIRM', message: 'This order went out on trip VP/1, completed before trip stock reconciliation went live …',
        restoreLines: [{ product: 'Rice', qty: '3.000', unit: 'KG' }], reasonMin: 10 } });
    await user.click(await screen.findByRole('button', { name: /^cancel$/i }));
    expect(screen.getByText(/completed before trip stock reconciliation went live/)).toBeInTheDocument();
    expect(screen.getByText('+3.000 KG')).toBeInTheDocument();
    const confirm = screen.getByRole('button', { name: 'Cancel order' });
    expect(confirm).toBeDisabled();
    await user.click(screen.getByLabelText(/counted these goods at the godown/i));
    expect(confirm).toBeDisabled(); // reason still missing
    await user.type(screen.getByPlaceholderText(/shop closed/i), 'short');
    expect(confirm).toBeDisabled();
    await user.type(screen.getByPlaceholderText(/shop closed/i), ' — counted 3 KG at Main Godown');
    expect(confirm).toBeEnabled();
    await user.click(confirm);
    await new Promise((r) => setTimeout(r, 0));
    expect(apiPost).toHaveBeenCalledWith('/orders/o1/status', expect.objectContaining({ status: 'CANCELLED', physicalReturnConfirmed: true,
      remarks: 'short — counted 3 KG at Main Godown' }));
  });

  it('no guard (e.g. not dispatched on a vehicle): unchanged dialog, no flag sent', async () => {
    const user = userEvent.setup();
    apiPost.mockResolvedValue({});
    setup({ ...baseOrder, allowedTransitions: ['OUT_FOR_DELIVERY', 'CANCELLED'], cancellation: { mode: 'NONE', message: '' } });
    await user.click(await screen.findByRole('button', { name: /^cancel$/i }));
    await user.click(screen.getByRole('button', { name: 'Cancel order' }));
    await new Promise((r) => setTimeout(r, 0));
    expect(apiPost.mock.calls[0][1]).toEqual({ status: 'CANCELLED', remarks: '' });
  });
});
