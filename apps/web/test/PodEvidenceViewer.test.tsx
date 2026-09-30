import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen, waitFor } from '@testing-library/react';
import * as React from 'react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import type { PodOrderEvidence } from '@/types/podEvidence';

/** Admin POD evidence viewer — Vehicle Planning Phase 6E3. */

const fetchAdminPodEvidence = vi.fn();
const fetchEvidenceImageUrl = vi.fn();
vi.mock('@/lib/podEvidenceApi', () => ({
  fetchAdminPodEvidence: (...args: unknown[]) => fetchAdminPodEvidence(...args),
  fetchEvidenceImageUrl: (...args: unknown[]) => fetchEvidenceImageUrl(...args),
}));

const { PodEvidenceViewer, PodStatusBadge } = await import('@/components/vehiclePlans/PodEvidenceViewer');

function orderEvidence(overrides: Partial<PodOrderEvidence> = {}): PodOrderEvidence {
  return {
    orderId: 'o1',
    orderNumber: 'SO/1',
    orderStatus: 'DELIVERED',
    retailer: { id: 'r1', name: 'Shop One', code: 'SHOP1' },
    podStatus: 'COMPLETE',
    events: [
      {
        eventId: 'ev1', eventType: 'DELIVERED', occurredAt: '2026-09-08T10:00:00.000Z',
        driverName: 'Suresh Kumar', driverCode: 'DRV-1', recipientName: 'Shop Owner',
        notes: 'Left at counter', failureReason: null,
        photoExceptionFlag: false, photoExceptionReason: null,
        signatureExceptionFlag: false, signatureExceptionReason: null,
      },
    ],
    evidence: [
      { evidenceId: 'e1', evidenceType: 'DELIVERY_PHOTO', eventId: 'ev1', status: 'ATTACHED', createdAt: '2026-09-08T10:00:00.000Z', attachedAt: '2026-09-08T10:00:01.000Z', viewUrl: '/evidence/e1/view' },
      { evidenceId: 'e2', evidenceType: 'SIGNATURE', eventId: 'ev1', status: 'ATTACHED', createdAt: '2026-09-08T10:00:00.000Z', attachedAt: '2026-09-08T10:00:01.000Z', viewUrl: '/evidence/e2/view' },
    ],
    ...overrides,
  };
}

function setup(orderId: string | null, onOpenChange = vi.fn()) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return {
    onOpenChange,
    ...render(
      <QueryClientProvider client={client}>
        <PodEvidenceViewer planId="p1" orderId={orderId} orderNumber="SO/1" onOpenChange={onOpenChange} />
      </QueryClientProvider>,
    ),
  };
}

beforeEach(() => {
  fetchAdminPodEvidence.mockReset();
  fetchEvidenceImageUrl.mockReset();
  fetchEvidenceImageUrl.mockResolvedValue('blob:mock-url');
});

describe('PodStatusBadge', () => {
  it('1. renders the exact label for each of the four states', () => {
    const { rerender } = render(<PodStatusBadge status="COMPLETE" />);
    expect(screen.getByText('POD Complete')).toBeInTheDocument();

    rerender(<PodStatusBadge status="PARTIAL" />);
    expect(screen.getByText('POD Partial')).toBeInTheDocument();

    rerender(<PodStatusBadge status="MISSING" />);
    expect(screen.getByText('Missing POD')).toBeInTheDocument();

    rerender(<PodStatusBadge status="NOT_APPLICABLE" />);
    expect(screen.getByText('Not Applicable')).toBeInTheDocument();
  });
});

describe('PodEvidenceViewer', () => {
  it('2. does not render/fetch anything while closed (orderId null)', () => {
    setup(null);
    expect(fetchAdminPodEvidence).not.toHaveBeenCalled();
    expect(screen.queryByText(/proof of delivery/i)).not.toBeInTheDocument();
  });

  it('3. shows a loading state while the metadata request is in flight', async () => {
    fetchAdminPodEvidence.mockReturnValue(new Promise(() => {})); // never resolves
    setup('o1');
    expect(await screen.findByText(/loading pod evidence/i)).toBeInTheDocument();
  });

  it('4. shows an error state with a retry action when the request fails', async () => {
    fetchAdminPodEvidence.mockRejectedValue(new Error('network down'));
    setup('o1');
    expect(await screen.findByText(/something went wrong/i)).toBeInTheDocument();
    expect(screen.getByRole('button', { name: /try again/i })).toBeInTheDocument();
  });

  it('5. COMPLETE — renders both a delivery photo and a signature image, plus driver/recipient/notes', async () => {
    fetchAdminPodEvidence.mockResolvedValue(orderEvidence());
    setup('o1');

    expect(await screen.findByText('POD Complete')).toBeInTheDocument();
    expect(screen.getByText('Shop One')).toBeInTheDocument();
    expect(screen.getByText('Suresh Kumar')).toBeInTheDocument();
    expect(screen.getByText('Shop Owner')).toBeInTheDocument();
    expect(screen.getByText('Left at counter')).toBeInTheDocument();

    await waitFor(() => {
      expect(screen.getAllByRole('img')).toHaveLength(2);
    });
    expect(fetchEvidenceImageUrl).toHaveBeenCalledWith('e1');
    expect(fetchEvidenceImageUrl).toHaveBeenCalledWith('e2');
    expect(screen.getByAltText('Delivery photo')).toBeInTheDocument();
    expect(screen.getByAltText('Recipient signature')).toBeInTheDocument();
  });

  it('6. multiple delivery photos all render as separate images', async () => {
    fetchAdminPodEvidence.mockResolvedValue(orderEvidence({
      evidence: [
        { evidenceId: 'e1', evidenceType: 'DELIVERY_PHOTO', eventId: 'ev1', status: 'ATTACHED', createdAt: 'x', attachedAt: 'x', viewUrl: '/evidence/e1/view' },
        { evidenceId: 'e3', evidenceType: 'DELIVERY_PHOTO', eventId: 'ev1', status: 'ATTACHED', createdAt: 'x', attachedAt: 'x', viewUrl: '/evidence/e3/view' },
        { evidenceId: 'e2', evidenceType: 'SIGNATURE', eventId: 'ev1', status: 'ATTACHED', createdAt: 'x', attachedAt: 'x', viewUrl: '/evidence/e2/view' },
      ],
    }));
    setup('o1');

    await waitFor(() => expect(screen.getAllByAltText('Delivery photo')).toHaveLength(2));
  });

  it('7. MISSING — shows the badge, the informational note, and renders zero evidence images', async () => {
    fetchAdminPodEvidence.mockResolvedValue(orderEvidence({ podStatus: 'MISSING', evidence: [] }));
    setup('o1');

    expect(await screen.findByText('Missing POD')).toBeInTheDocument();
    expect(screen.getByText(/no photo or signature evidence is on file/i)).toBeInTheDocument();
    expect(screen.queryAllByRole('img')).toHaveLength(0);
    expect(fetchEvidenceImageUrl).not.toHaveBeenCalled();
  });

  it('8. PARTIAL — shows exactly the one evidence item that exists', async () => {
    fetchAdminPodEvidence.mockResolvedValue(orderEvidence({
      podStatus: 'PARTIAL',
      evidence: [{ evidenceId: 'e1', evidenceType: 'DELIVERY_PHOTO', eventId: 'ev1', status: 'ATTACHED', createdAt: 'x', attachedAt: 'x', viewUrl: '/evidence/e1/view' }],
    }));
    setup('o1');

    expect(await screen.findByText('POD Partial')).toBeInTheDocument();
    await waitFor(() => expect(screen.getAllByRole('img')).toHaveLength(1));
  });

  it('9. a FAILED event with a failure reason is shown, distinct from a delivered order\'s recipient field', async () => {
    fetchAdminPodEvidence.mockResolvedValue(orderEvidence({
      orderStatus: 'DISPATCHED',
      podStatus: 'NOT_APPLICABLE',
      evidence: [{ evidenceId: 'e1', evidenceType: 'EXCEPTION_PHOTO', eventId: 'ev1', status: 'ATTACHED', createdAt: 'x', attachedAt: 'x', viewUrl: '/evidence/e1/view' }],
      events: [{
        eventId: 'ev1', eventType: 'FAILED', occurredAt: '2026-09-08T10:00:00.000Z',
        driverName: 'Suresh Kumar', driverCode: 'DRV-1', recipientName: null, notes: null, failureReason: 'SHOP_CLOSED',
        photoExceptionFlag: null, photoExceptionReason: null, signatureExceptionFlag: null, signatureExceptionReason: null,
      }],
    }));
    setup('o1');

    expect(await screen.findByText('Failed')).toBeInTheDocument();
    expect(screen.getByText('Shop closed')).toBeInTheDocument();
    expect(screen.queryByText('Recipient')).not.toBeInTheDocument();
    await waitFor(() => expect(screen.getAllByAltText('Exception photo')).toHaveLength(1));
  });

  it('10. closing the dialog calls onOpenChange(false), and the query key is scoped to the specific order', async () => {
    fetchAdminPodEvidence.mockResolvedValue(orderEvidence());
    const { onOpenChange } = setup('o1');
    await screen.findByText('POD Complete');

    expect(fetchAdminPodEvidence).toHaveBeenCalledWith('p1', 'o1');

    const closeButtons = screen.getAllByRole('button', { name: /close/i });
    closeButtons[closeButtons.length - 1].click();
    await waitFor(() => expect(onOpenChange).toHaveBeenCalledWith(false));
  });

  it('12. a structured photo exception is rendered with its reason, labeled "recorded by driver", not "approved"', async () => {
    fetchAdminPodEvidence.mockResolvedValue(orderEvidence({
      podStatus: 'PARTIAL',
      evidence: [{ evidenceId: 'e2', evidenceType: 'SIGNATURE', eventId: 'ev1', status: 'ATTACHED', createdAt: 'x', attachedAt: 'x', viewUrl: '/evidence/e2/view' }],
      events: [{
        eventId: 'ev1', eventType: 'DELIVERED', occurredAt: '2026-09-08T10:00:00.000Z',
        driverName: 'Suresh Kumar', driverCode: 'DRV-1', recipientName: 'Shop Owner', notes: 'Ordinary delivery note', failureReason: null,
        photoExceptionFlag: true, photoExceptionReason: 'Camera broken', signatureExceptionFlag: false, signatureExceptionReason: null,
      }],
    }));
    setup('o1');

    expect(await screen.findByText(/photo not captured/i)).toBeInTheDocument();
    expect(screen.getByText(/recorded by driver/i)).toBeInTheDocument();
    expect(screen.getByText(/camera broken/i)).toBeInTheDocument();
    expect(screen.queryByText(/approved/i)).not.toBeInTheDocument();
    // Normal notes are shown separately, never merged with the exception block.
    expect(screen.getByText('Ordinary delivery note')).toBeInTheDocument();
  });

  it('13. both structured exceptions render together, each with its own reason', async () => {
    fetchAdminPodEvidence.mockResolvedValue(orderEvidence({
      podStatus: 'COMPLETE',
      evidence: [],
      events: [{
        eventId: 'ev1', eventType: 'DELIVERED', occurredAt: '2026-09-08T10:00:00.000Z',
        driverName: 'Suresh Kumar', driverCode: 'DRV-1', recipientName: 'Shop Owner', notes: null, failureReason: null,
        photoExceptionFlag: true, photoExceptionReason: 'Camera broken',
        signatureExceptionFlag: true, signatureExceptionReason: 'No signal to load canvas',
      }],
    }));
    setup('o1');

    expect(await screen.findByText(/photo not captured/i)).toBeInTheDocument();
    expect(screen.getByText(/recipient unable to sign/i)).toBeInTheDocument();
    expect(screen.getByText(/camera broken/i)).toBeInTheDocument();
    expect(screen.getByText(/no signal to load canvas/i)).toBeInTheDocument();
  });

  it('14. a legacy DELIVERED row (both flags null) shows the neutral legacy label, not an exception block', async () => {
    fetchAdminPodEvidence.mockResolvedValue(orderEvidence({
      podStatus: 'MISSING',
      evidence: [],
      events: [{
        eventId: 'ev1', eventType: 'DELIVERED', occurredAt: '2026-09-08T10:00:00.000Z',
        driverName: 'Suresh Kumar', driverCode: 'DRV-1', recipientName: 'Shop Owner', notes: null, failureReason: null,
        photoExceptionFlag: null, photoExceptionReason: null, signatureExceptionFlag: null, signatureExceptionReason: null,
      }],
    }));
    setup('o1');

    expect(await screen.findByText(/legacy delivery record/i)).toBeInTheDocument();
    expect(screen.queryByText(/photo not captured/i)).not.toBeInTheDocument();
    expect(screen.queryByText(/recipient unable to sign/i)).not.toBeInTheDocument();
  });

  it('11. a failed individual image fetch shows a per-image error without crashing the rest of the viewer', async () => {
    fetchAdminPodEvidence.mockResolvedValue(orderEvidence());
    fetchEvidenceImageUrl.mockImplementation((id: string) =>
      id === 'e1' ? Promise.reject(new Error('load failed')) : Promise.resolve('blob:mock-url'));
    setup('o1');

    expect(await screen.findByText(/could not load this image/i)).toBeInTheDocument();
    // The signature still renders successfully alongside the failed photo.
    await waitFor(() => expect(screen.getByAltText('Recipient signature')).toBeInTheDocument());
  });
});
