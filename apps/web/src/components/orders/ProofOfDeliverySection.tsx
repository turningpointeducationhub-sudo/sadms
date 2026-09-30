import * as React from 'react';
import { Camera } from 'lucide-react';
import type { OrderStatus } from '@sfa/shared';
import { Button, Card, CardContent, CardHeader, CardTitle } from '@/components/ui';
import { PodEvidenceViewer, PodStatusBadge } from '@/components/vehiclePlans/PodEvidenceViewer';
import type { PodStatus } from '@/types/podEvidence';

/**
 * Order Detail — Proof of Delivery — Vehicle Planning Phase 6E3B.
 *
 * Admin-only (the parent page gates rendering this at all — see
 * OrderDetailPage.tsx's own `isAdmin` check), mirroring PaymentSection's
 * own self-contained Card shape on this page. Reuses PodStatusBadge and
 * PodEvidenceViewer verbatim — no forked second viewer — via the viewer's
 * order-only mode (no planId passed), which resolves everything from
 * orderId alone through GET /orders/{orderId}/pod-evidence, regardless of
 * whether this order still has an active vehicle-plan membership.
 */
export function ProofOfDeliverySection({
  orderId, orderNumber, orderStatus, podStatus,
}: {
  orderId: string;
  orderNumber: string;
  orderStatus: OrderStatus;
  podStatus?: PodStatus;
}) {
  const [viewerOpen, setViewerOpen] = React.useState(false);

  return (
    <Card>
      <CardHeader>
        <CardTitle className="flex items-center gap-2">
          <Camera className="size-4 text-muted-foreground" /> Proof of Delivery
        </CardTitle>
      </CardHeader>
      <CardContent className="text-sm">
        {orderStatus !== 'DELIVERED' ? (
          <p className="text-muted-foreground">Proof of delivery will be available after delivery.</p>
        ) : (
          <div className="flex items-center justify-between gap-3">
            <PodStatusBadge status={podStatus ?? 'MISSING'} />
            <Button variant="outline" size="sm" onClick={() => setViewerOpen(true)}>
              View POD
            </Button>
          </div>
        )}
      </CardContent>

      <PodEvidenceViewer
        orderId={viewerOpen ? orderId : null}
        orderNumber={orderNumber}
        onOpenChange={(open) => setViewerOpen(open)}
      />
    </Card>
  );
}
