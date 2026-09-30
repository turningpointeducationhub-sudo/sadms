import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen } from '@testing-library/react';
import * as React from 'react';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi } from 'vitest';

/**
 * "Approved Bills" terminology fix — order-detail action button.
 *
 * The button that downloads the purchase-order PDF used to read "PO"; the
 * client wants "Bill" so it reads consistently with the dashboard's
 * "Approved Bills" tile and the PDF's own new "Approved Bill" heading. The
 * document-type key passed to openDocument() ('purchase-order') and the
 * route it hits are unchanged — only the button's visible text changed.
 */

const apiGet = vi.fn();
vi.mock('@/lib/api', async () => {
  const actual = await vi.importActual<typeof import('@/lib/api')>('@/lib/api');

  return { ...actual, apiGet: (...args: unknown[]) => apiGet(...args) };
});

const { OrderDetailPage } = await import('@/pages/OrderDetailPage');

const order = {
  id: 'o1',
  orderNumber: 'ORD-0001',
  status: 'APPROVED' as const,
  source: 'APP',
  orderDate: '2026-09-01T10:00:00Z',
  notes: null,
  cancelReason: null,
  subtotal: 1000, discountAmount: 0, taxableAmount: 1000,
  cgstAmount: 90, sgstAmount: 90, igstAmount: 0, cessAmount: 0, roundOff: 0,
  totalAmount: 1180, totalWeightKg: 10, totalVolumeLtr: 5, totalQuantity: 2,
  allowedTransitions: [],
  retailer: { id: 'r1', code: 'R001', shopName: 'Test Shop', phone: '9999999999', gstin: null },
  salesExecutive: { employeeCode: 'EMP001', user: { name: 'Test Exec' } },
  placedBy: { name: 'Test Exec' },
  deliveryAddress: null,
  items: [],
  statusHistory: [],
  invoice: null,
};

function setup() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });

  return render(
    <QueryClientProvider client={client}>
      <MemoryRouter initialEntries={['/orders/o1']}>
        <Routes>
          <Route path="/orders/:id" element={<OrderDetailPage />} />
        </Routes>
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

describe('OrderDetailPage — document action buttons', () => {
  beforeEach(() => {
    apiGet.mockReset();
    apiGet.mockResolvedValue(order);
  });

  it('the purchase-order download button now reads "Bill", not "PO"', async () => {
    setup();

    expect(await screen.findByRole('button', { name: /^bill$/i })).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /^po$/i })).not.toBeInTheDocument();
  });

  it('Challan and Invoice buttons are untouched', async () => {
    setup();

    expect(await screen.findByRole('button', { name: /challan/i })).toBeInTheDocument();
    // No invoice yet on this order (invoice: null) — button correctly absent, unrelated to this change.
    expect(screen.queryByRole('button', { name: /^invoice$/i })).not.toBeInTheDocument();
  });
});
