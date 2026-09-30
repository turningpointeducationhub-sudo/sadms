import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen } from '@testing-library/react';
import * as React from 'react';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { describe, expect, it, vi } from 'vitest';

// Handover verification OBS-10 (2026-09-29): which status buttons does Order details render per role?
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

describe('OBS-10 — Order details status buttons by role', () => {
  for (const role of ['SALES_EXECUTIVE', 'RETAILER'] as const) {
    it(`${role} is shown the forward "Out for Delivery" button (server answers 403) and a Cancel button (server allows it)`, async () => {
      setup(role);
      expect(await screen.findByRole('button', { name: /out for delivery/i })).toBeInTheDocument();
      expect(screen.getByRole('button', { name: /^cancel$/i })).toBeInTheDocument();
    });
  }
});
