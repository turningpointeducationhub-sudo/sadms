import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen } from '@testing-library/react';
import * as React from 'react';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { describe, expect, it, vi } from 'vitest';

// P18 (2026-09-29, OBS-10): Order details renders exactly the transitions the server returns for this role.
const apiGet = vi.fn();
vi.mock('@/lib/api', async () => {
  const actual = await vi.importActual<typeof import('@/lib/api')>('@/lib/api');
  return { ...actual, apiGet: (...args: unknown[]) => apiGet(...args) };
});
const { OrderDetailPage } = await import('@/pages/OrderDetailPage');
const { useAuth } = await import('@/store/auth');

const order = {
  id: 'o1', orderNumber: 'SO/2026-27/00001', status: 'DISPATCHED' as const, source: 'SALES_EXECUTIVE',
  orderDate: '2026-09-01T10:00:00Z', notes: null, cancelReason: null,
  subtotal: 300, discountAmount: 0, taxableAmount: 300, cgstAmount: 0, sgstAmount: 0, igstAmount: 0, cessAmount: 0, roundOff: 0,
  totalAmount: 300, totalWeightKg: 3, totalVolumeLtr: 0, totalQuantity: 3,
  allowedTransitions: ['OUT_FOR_DELIVERY', 'CANCELLED'],   // exactly what the API returned to se1 in verify_obs.php 10.1
  retailer: { id: 'r1', code: 'R1', shopName: 'Synthetic Shop', phone: null, gstin: null },
  salesExecutive: { employeeCode: 'SE1', user: { name: 'Synthetic Exec' } }, placedBy: { name: 'Synthetic Exec' },
  deliveryAddress: null, items: [], statusHistory: [], invoice: null, hasPendingRateRequest: false,
};

function setup(role: 'SALES_EXECUTIVE' | 'RETAILER') {
  useAuth.setState({ status: 'authenticated', user: { id: 'u1', name: 'Synthetic', role } as never });
  apiGet.mockReset(); apiGet.mockResolvedValue(order);
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(<QueryClientProvider client={client}><MemoryRouter initialEntries={['/orders/o1']}>
    <Routes><Route path="/orders/:id" element={<OrderDetailPage />} /></Routes></MemoryRouter></QueryClientProvider>);
}

describe('P18 — Order details status buttons follow the server list', () => {
  it('with the pre-P18 list, SALES_EXECUTIVE saw a forward button the server refuses', async () => {
    setup('SALES_EXECUTIVE');
    expect(await screen.findByRole('button', { name: /out for delivery/i })).toBeInTheDocument();
  });

  for (const role of ['SALES_EXECUTIVE', 'RETAILER'] as const) {
    it(`${role}: an empty list (dispatched/invoiced order after P18) shows no Cancel and no forward button`, async () => {
      useAuth.setState({ status: 'authenticated', user: { id: 'u1', name: 'Synthetic', role } as never });
      apiGet.mockReset(); apiGet.mockResolvedValue({ ...order, allowedTransitions: [] });
      const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
      render(<QueryClientProvider client={client}><MemoryRouter initialEntries={['/orders/o1']}>
        <Routes><Route path="/orders/:id" element={<OrderDetailPage />} /></Routes></MemoryRouter></QueryClientProvider>);
      expect(await screen.findByRole('button', { name: /challan/i })).toBeInTheDocument();
      expect(screen.queryByRole('button', { name: /^cancel$/i })).not.toBeInTheDocument();
      expect(screen.queryByRole('button', { name: /out for delivery/i })).not.toBeInTheDocument();
    });
  }

  it('SALES_EXECUTIVE: a PENDING order with [CANCELLED] shows Cancel and no forward button', async () => {
    useAuth.setState({ status: 'authenticated', user: { id: 'u1', name: 'Synthetic', role: 'SALES_EXECUTIVE' } as never });
    apiGet.mockReset(); apiGet.mockResolvedValue({ ...order, status: 'PENDING', allowedTransitions: ['CANCELLED'] });
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(<QueryClientProvider client={client}><MemoryRouter initialEntries={['/orders/o1']}>
      <Routes><Route path="/orders/:id" element={<OrderDetailPage />} /></Routes></MemoryRouter></QueryClientProvider>);
    expect(await screen.findByRole('button', { name: /^cancel$/i })).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /^approved$/i })).not.toBeInTheDocument();
  });
});
