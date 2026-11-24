import {
  formatCurrency, formatNumber, ORDER_PIPELINE, ORDER_STATUS_TONE,
  type OrderStatus,
} from '@sfa/shared';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import {
  ArrowLeft, Check, FileText, IndianRupee, Receipt, Truck, X,
} from 'lucide-react';
import * as React from 'react';
import { useNavigate, useParams } from 'react-router-dom';
import { toast } from 'sonner';
import {
  Badge, Button, Card, CardContent, CardHeader, CardTitle, ErrorState, Field, Input,
  LoadingBlock, PageHeader,
} from '@/components/ui';
import {
  Dialog, DialogBody, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle,
} from '@/components/ui/dialog';
import { CreditNoteSection } from '@/components/orders/CreditNoteSection';
import { DeliveryOutcomesSection } from '@/components/orders/DeliveryOutcomesSection';
import { DeliveryReconciliationSection } from '@/components/orders/DeliveryReconciliationSection';
import { PaymentSection } from '@/components/orders/PaymentSection';
import { ProofOfDeliverySection } from '@/components/orders/ProofOfDeliverySection';
import { RateChangeRequestDialog } from '@/components/orders/RateChangeRequestDialog';
import { apiGet, apiPost, getAccessToken, parseApiError } from '@/lib/api';
import { screenLocale, statusLabel, translate, useT } from '@/i18n';
import { localizeServerMessage } from '@/i18n/serverMessages';
import { cn } from '@/lib/utils';
import { useAuth } from '@/store/auth';
import type { PodStatus } from '@/types/podEvidence';
import type { PaymentStatus } from '@/lib/paymentStatus';

/**
 * Open a generated PDF.
 *
 * Fetched with the Authorization header rather than opened as a plain link:
 * the access token lives in memory, so `window.open(url)` would arrive
 * unauthenticated, and putting the token in the URL would leave it in browser
 * history and every proxy log along the way.
 */
async function openDocument(orderId: string, document_: 'invoice' | 'purchase-order' | 'challan') {
  const url = `${import.meta.env.VITE_API_URL}/documents/orders/${orderId}/${document_}.pdf`;

  const response = await fetch(url, {
    headers: { Authorization: `Bearer ${getAccessToken() ?? ''}` },
    credentials: 'include',
  });

  if (!response.ok) {
    const payload = (await response.json().catch(() => null)) as
      | { error?: { message?: string } } | null;

    toast.error(payload?.error?.message ?? translate('od.docFailed'));

    return;
  }

  const blobUrl = URL.createObjectURL(await response.blob());

  window.open(blobUrl, '_blank', 'noopener');

  // Revoked on a delay so the new tab has time to load it first.
  setTimeout(() => URL.revokeObjectURL(blobUrl), 60_000);
}

interface OrderDetail {
  id: string;
  orderNumber: string;
  status: OrderStatus;
  source: string;
  orderDate: string;
  notes: string | null;
  cancelReason: string | null;
  subtotal: number;
  discountAmount: number;
  taxableAmount: number;
  cgstAmount: number;
  sgstAmount: number;
  igstAmount: number;
  cessAmount: number;
  roundOff: number;
  totalAmount: number;
  /** Cached fields PaymentService keeps in sync — the live figures for the
   *  order screen come from /orders/{id}/payments instead (PaymentSection),
   *  since that recomputes from `payments` on every read; these three are
   *  here for completeness (e.g. the Orders list) rather than used below. */
  paidAmount: number;
  paymentStatus: PaymentStatus;
  balance: number;
  totalWeightKg: number;
  totalVolumeLtr: number;
  totalQuantity: number;
  allowedTransitions: OrderStatus[];
  /** P35 — true when Dispatched is not offered because orders leave only on a vehicle plan (absent from older servers). */
  vehiclePlanRequired?: boolean;
  /** P28b — the dispatched-order cancellation guard (null when not relevant). */
  cancellation?: {
    mode: 'NONE' | 'REFUSED' | 'LEGACY_CONFIRM';
    message: string;
    /** LEGACY_CONFIRM only: exactly what cancelling puts back into stock (the whole order, once). */
    restoreLines?: { product: string; qty: string; unit: string }[];
    reasonMin?: number;
  } | null;
  retailer: { id: string; code: string; shopName: string; phone: string; gstin: string | null };
  salesExecutive: { employeeCode: string; user: { name: string } } | null;
  placedBy: { name: string };
  deliveryAddress: {
    addressLine1: string; addressLine2: string | null; city: string;
    stateCode: string; pincode: string;
  } | null;
  items: Array<{
    id: string; productName: string; sku: string; hsnCode: string | null; unitCode: string;
    quantity: number; unitPrice: number; mrp: number; taxRate: number;
    taxableAmount: number; cgstAmount: number; sgstAmount: number; igstAmount: number;
    lineTotal: number; weightKg: number; volumeLtr: number;
  }>;
  statusHistory: Array<{
    id: string; fromStatus: OrderStatus | null; toStatus: OrderStatus;
    remarks: string | null; createdAt: string; changedBy: { name: string } | null;
  }>;
  invoice: { id: string; invoiceNumber: string; invoiceDate: string; totalAmount: number } | null;
  /** True while any order_rate_change_requests row for this order is still
   *  PENDING (OrderController.php) — the Bill must not be handed out while
   *  a line's rate is still disputed. */
  hasPendingRateRequest: boolean;
  /** Vehicle Planning Phase 6E3B — Admin only; absent entirely (never
   *  present as undefined/null) for any other role. */
  podStatus?: PodStatus;
}

/**
 * A rate change requested for one order_item — never a change to the
 * product master, and per the backend's own rule, at most one PENDING row
 * per item, with an APPROVED one permanent (see RateChangeRequestController.php).
 */
interface RateChangeRequestRow {
  id: string;
  orderItemId: string;
  originalRate: number;
  requestedRate: number;
  reason: string | null;
  status: 'PENDING' | 'APPROVED' | 'REJECTED';
  requestedAt: string;
  decidedByName: string | null;
  decidedAt: string | null;
  remarks: string | null;
}

/** The one request that matters for a line right now: an APPROVED one is
 *  permanent and wins outright; otherwise a still-PENDING one; otherwise
 *  the most recent decision (REJECTED), if any. */
function currentRequestFor(itemId: string, requests: RateChangeRequestRow[]): RateChangeRequestRow | null {
  const forItem = requests.filter((r) => r.orderItemId === itemId);

  return forItem.find((r) => r.status === 'APPROVED')
    ?? forItem.find((r) => r.status === 'PENDING')
    ?? forItem.slice().sort((a, b) => b.requestedAt.localeCompare(a.requestedAt))[0]
    ?? null;
}

export function OrderDetailPage() {
  const t = useT();
  const { id } = useParams<{ id: string }>();
  const navigate = useNavigate();
  const queryClient = useQueryClient();
  const isExecutive = useAuth((state) => state.user?.role === 'SALES_EXECUTIVE');
  const isAdmin = useAuth((state) => state.user?.role === 'SUPER_ADMIN');

  const [cancelOpen, setCancelOpen] = React.useState(false);
  const [cancelReason, setCancelReason] = React.useState('');
  const [physicalReturnConfirmed, setPhysicalReturnConfirmed] = React.useState(false);
  const [rateRequestItem, setRateRequestItem] = React.useState<{ id: string; productName: string; unitPrice: number } | null>(null);

  const order = useQuery({
    queryKey: ['orders', id],
    queryFn: () => apiGet<OrderDetail>(`/orders/${id}`),
    enabled: Boolean(id),
  });

  // Only meaningful for the Sales Executive who can act on it here — Admin
  // reviews these from the dedicated Rate Requests queue instead (Orders
  // page), not inline on every order they open.
  const rateRequests = useQuery({
    queryKey: ['orders', id, 'rate-requests'],
    queryFn: () => apiGet<{ requests: RateChangeRequestRow[] }>(`/orders/${id}/rate-requests`),
    enabled: Boolean(id) && isExecutive,
  });
  const requestsList = rateRequests.data?.requests ?? [];

  const transition = useMutation({
    mutationFn: ({ status, remarks, physicalReturnConfirmed }: { status: OrderStatus; remarks?: string; physicalReturnConfirmed?: boolean }) =>
      apiPost(`/orders/${id}/status`, physicalReturnConfirmed ? { status, remarks, physicalReturnConfirmed } : { status, remarks }),
    onSuccess: async (_data, variables) => {
      toast.success(translate('od.moved', { status: statusLabel(variables.status) }));
      setCancelOpen(false);
      setCancelReason('');
      setPhysicalReturnConfirmed(false);
      await queryClient.invalidateQueries({ queryKey: ['orders'] });
      await queryClient.invalidateQueries({ queryKey: ['dashboard'] });
    },
    onError: (error) => toast.error(parseApiError(error).message),
  });

  if (order.isLoading) return <LoadingBlock label={t('od.loading')} />;
  if (order.isError || !order.data) {
    return <ErrorState message={parseApiError(order.error).message} onRetry={() => void order.refetch()} />;
  }

  const data = order.data;
  const isClosed = ['DELIVERED', 'CANCELLED', 'REJECTED'].includes(data.status);

  // Forward-only actions get primary buttons; cancelling is separated out so
  // it cannot be hit while reaching for "approve".
  const forwardActions = data.allowedTransitions.filter(
    (status) => status !== 'CANCELLED' && status !== 'REJECTED',
  );
  const canCancel = data.allowedTransitions.includes('CANCELLED');
  // P28b — goods out on (or back from) a vehicle trip are resolved by receipt + closure, not cancellation.
  const cancelRefusedReason = data.cancellation?.mode === 'REFUSED' ? data.cancellation.message : null;
  const needsPhysicalConfirm = data.cancellation?.mode === 'LEGACY_CONFIRM';
  const legacyReasonMin = data.cancellation?.reasonMin ?? 10;
  const legacyReasonShort = needsPhysicalConfirm && cancelReason.trim().length < legacyReasonMin;

  return (
    <>
      <PageHeader
        title={data.orderNumber}
        description={`${data.retailer.shopName} · ${new Date(data.orderDate).toLocaleString(screenLocale(), {
          day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit',
        })}`}
        actions={
          <>
            <Button variant="outline" onClick={() => navigate('/orders')}>
              <ArrowLeft /> {t('common.back')}
            </Button>

            <Button
              variant="outline"
              disabled={data.hasPendingRateRequest}
              title={data.hasPendingRateRequest
                ? t('od.billBlocked')
                : undefined}
              onClick={() => void openDocument(data.id, 'purchase-order')}
            >
              <FileText /> {data.hasPendingRateRequest ? t('od.ratePending') : t('od.bill')}
            </Button>
            <Button variant="outline" onClick={() => void openDocument(data.id, 'challan')}>
              <Truck /> {t('od.challan')}
            </Button>
            {/* An invoice only exists from dispatch onward. */}
            {data.invoice && (
              <Button variant="outline" onClick={() => void openDocument(data.id, 'invoice')}>
                <Receipt /> {t('od.invoice')}
              </Button>
            )}
            {canCancel && (
              <Button variant="outline" className="text-destructive" onClick={() => setCancelOpen(true)}>
                <X /> {t('common.cancel')}
              </Button>
            )}
            {forwardActions.map((status) => (
              <Button
                key={status}
                loading={transition.isPending}
                onClick={() => transition.mutate({ status })}
              >
                <Check /> {statusLabel(status)}
              </Button>
            ))}
          </>
        }
      />

      {data.vehiclePlanRequired && (
        <p className="mb-4 flex flex-wrap items-center gap-2 rounded-md border border-border bg-muted/40 px-3 py-2 text-sm text-muted-foreground" role="note">
          <span>{t('vp.orderNeedsPlan')}</span>
          <Button size="sm" variant="outline" onClick={() => navigate('/vehicle-plans/new')}>{t('vp.openPlanning')}</Button>
        </p>
      )}

      {cancelRefusedReason && (
        <p className="mb-4 rounded-md border border-border bg-muted/40 px-3 py-2 text-sm text-muted-foreground" role="note">
          {t('od.cancelUnavailable', { reason: cancelRefusedReason })}
        </p>
      )}

      {/* Pipeline. Cancelled orders show a banner instead — a progress bar for
          something that stopped is misleading. */}
      {['CANCELLED', 'REJECTED'].includes(data.status) ? (
        <Card className="mb-4 border-destructive/40 bg-destructive/5">
          <CardContent className="flex items-start gap-3">
            <X className="mt-0.5 size-5 shrink-0 text-destructive" />
            <div>
              <p className="font-medium text-destructive">
                {t('od.thisOrderWas', { status: statusLabel(data.status) })}
              </p>
              {data.cancelReason && <p className="mt-0.5 text-sm text-muted-foreground">{data.cancelReason}</p>}
            </div>
          </CardContent>
        </Card>
      ) : (
        <Card className="mb-4">
          <CardContent>
            <ol className="flex flex-wrap items-center gap-x-1 gap-y-3">
              {ORDER_PIPELINE.map((stage, index) => {
                const reached = ORDER_PIPELINE.indexOf(data.status) >= index;
                const current = data.status === stage;

                return (
                  <li key={stage} className="flex items-center gap-1">
                    <span
                      className={cn(
                        'flex items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-medium',
                        current ? 'bg-primary text-primary-foreground'
                          : reached ? 'bg-success/12 text-success' : 'bg-muted text-muted-foreground',
                      )}
                    >
                      {reached && !current && <Check className="size-3" />}
                      {statusLabel(stage)}
                    </span>
                    {index < ORDER_PIPELINE.length - 1 && (
                      <span className={cn('h-px w-4', reached ? 'bg-success/40' : 'bg-border')} />
                    )}
                  </li>
                );
              })}
            </ol>
          </CardContent>
        </Card>
      )}

      {/* min-w-0 on both grid columns: a grid item defaults to min-width:auto, so a wide table (Order lines,
          reconciliation, credit-note items) would stretch its whole column past the phone screen instead of
          scrolling inside its own overflow-x-auto wrapper. */}
      <div className="grid gap-4 xl:grid-cols-3">
        <div className="min-w-0 space-y-4 xl:col-span-2">
          <Card>
            <CardHeader>
              <CardTitle>{t('od.lines')}</CardTitle>
            </CardHeader>
            <CardContent className="p-0">
              <div className="scrollbar-thin overflow-x-auto">
                <table className="w-full text-sm">
                  <thead className="bg-muted/60">
                    <tr className="eyebrow border-b border-border text-muted-foreground">
                      <th className="px-3 py-2 text-left">{t('od.product')}</th>
                      <th className="px-3 py-2 text-left">HSN</th>
                      <th className="px-3 py-2 text-right">{t('od.qty')}</th>
                      <th className="px-3 py-2 text-right">{t('od.rate')}</th>
                      <th className="px-3 py-2 text-right">{t('od.taxable')}</th>
                      <th className="px-3 py-2 text-right">GST</th>
                      <th className="px-3 py-2 text-right">{t('od.weight')}</th>
                      <th className="px-3 py-2 text-right">{t('order.total')}</th>
                      {isExecutive && <th className="px-3 py-2 text-left">{t('od.rateRequest')}</th>}
                    </tr>
                  </thead>
                  <tbody>
                    {data.items.map((item) => {
                      const currentRequest = currentRequestFor(item.id, requestsList);

                      return (
                        <tr key={item.id} className="border-b border-border/60 last:border-0">
                          <td className="px-3 py-2">
                            <p className="font-medium">{item.productName}</p>
                            <p className="text-xs text-muted-foreground">{item.sku}</p>
                          </td>
                          <td className="px-3 py-2 font-mono text-xs">{item.hsnCode ?? '—'}</td>
                          <td className="px-3 py-2 text-right tabular">
                            {formatNumber(item.quantity, 0)} <span className="text-xs text-muted-foreground">{item.unitCode}</span>
                          </td>
                          <td className="px-3 py-2 text-right tabular">{formatCurrency(item.unitPrice)}</td>
                          <td className="px-3 py-2 text-right tabular">{formatCurrency(item.taxableAmount)}</td>
                          <td className="px-3 py-2 text-right tabular">
                            {formatCurrency(item.cgstAmount + item.sgstAmount + item.igstAmount)}
                            <span className="ml-1 text-xs text-muted-foreground">{item.taxRate}%</span>
                          </td>
                          <td className="px-3 py-2 text-right tabular">{formatNumber(item.weightKg, 3)}</td>
                          <td className="px-3 py-2 text-right font-medium tabular">{formatCurrency(item.lineTotal)}</td>
                          {isExecutive && (
                            <td className="px-3 py-2">
                              <RateRequestCell
                                request={currentRequest}
                                orderPending={data.status === 'PENDING'}
                                onRequest={() => setRateRequestItem({
                                  id: item.id, productName: item.productName, unitPrice: item.unitPrice,
                                })}
                              />
                            </td>
                          )}
                        </tr>
                      );
                    })}
                  </tbody>
                </table>
              </div>
            </CardContent>
          </Card>

          <Card>
            <CardHeader>
              <CardTitle>{t('od.timeline')}</CardTitle>
            </CardHeader>
            <CardContent>
              <ol className="space-y-3">
                {data.statusHistory.map((entry) => (
                  <li key={entry.id} className="flex gap-3">
                    <div className="mt-1 size-2 shrink-0 rounded-full bg-primary" />
                    <div className="min-w-0 flex-1">
                      <div className="flex flex-wrap items-center gap-2">
                        <Badge tone={ORDER_STATUS_TONE[entry.toStatus]}>
                          {statusLabel(entry.toStatus)}
                        </Badge>
                        <span className="text-xs text-muted-foreground">
                          {new Date(entry.createdAt).toLocaleString(screenLocale(), {
                            day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit',
                          })}
                          {entry.changedBy && ` · ${entry.changedBy.name}`}
                        </span>
                      </div>
                      {entry.remarks && <p className="mt-0.5 text-sm text-muted-foreground">{localizeServerMessage(entry.remarks)}</p>}
                    </div>
                  </li>
                ))}
              </ol>
            </CardContent>
          </Card>
        </div>

        <div className="min-w-0 space-y-4">
          <Card>
            <CardHeader>
              <CardTitle>{t('od.summary')}</CardTitle>
            </CardHeader>
            <CardContent className="space-y-1.5 text-sm">
              <Line label={t('od.subtotal')} value={formatCurrency(data.subtotal)} />
              {data.discountAmount > 0 && <Line label={t('od.discount')} value={`− ${formatCurrency(data.discountAmount)}`} />}
              <Line label={t('order.taxable')} value={formatCurrency(data.taxableAmount)} />
              {data.cgstAmount > 0 && <Line label="CGST" value={formatCurrency(data.cgstAmount)} />}
              {data.sgstAmount > 0 && <Line label="SGST" value={formatCurrency(data.sgstAmount)} />}
              {data.igstAmount > 0 && <Line label="IGST" value={formatCurrency(data.igstAmount)} />}
              {data.cessAmount > 0 && <Line label="Cess" value={formatCurrency(data.cessAmount)} />}
              {data.roundOff !== 0 && <Line label={t('od.roundOff')} value={formatCurrency(data.roundOff)} />}
              <div className="mt-2 flex justify-between border-t border-border pt-2 text-base font-semibold">
                <span>{t('order.total')}</span>
                <span className="tabular">{formatCurrency(data.totalAmount)}</span>
              </div>
              <div className="mt-3 grid grid-cols-2 gap-2 border-t border-border pt-3 text-xs text-muted-foreground">
                <div>
                  <p className="eyebrow">{t('od.weight')}</p>
                  <p className="text-sm font-medium text-foreground tabular">{formatNumber(data.totalWeightKg, 3)} KG</p>
                </div>
                <div>
                  <p className="eyebrow">{t('od.volume')}</p>
                  <p className="text-sm font-medium text-foreground tabular">{formatNumber(data.totalVolumeLtr, 2)} L</p>
                </div>
              </div>
            </CardContent>
          </Card>

          <PaymentSection orderId={data.id} orderStatus={data.status} />

          {/* P21 — driver outcomes + payment choice; renders only once a driver attempt exists. */}
          {(isAdmin || isExecutive) && <DeliveryOutcomesSection orderId={data.id} canManageCheques={isAdmin} />}

          {isAdmin && (
            <ProofOfDeliverySection orderId={data.id} orderNumber={data.orderNumber} orderStatus={data.status} podStatus={data.podStatus} />
          )}

          {isAdmin && (
            <DeliveryReconciliationSection orderId={data.id} orderNumber={data.orderNumber} />
          )}

          {isAdmin && (
            <CreditNoteSection orderId={data.id} />
          )}

          {data.invoice && (
            <Card>
              <CardHeader>
                <CardTitle>{t('od.invoice')}</CardTitle>
              </CardHeader>
              <CardContent className="text-sm">
                <div className="flex items-center gap-2">
                  <FileText className="size-4 text-muted-foreground" />
                  <span className="font-mono">{data.invoice.invoiceNumber}</span>
                </div>
                <p className="mt-1 text-xs text-muted-foreground">
                  {t('od.raised', { date: new Date(data.invoice.invoiceDate).toLocaleDateString(screenLocale()) })} ·{' '}
                  {formatCurrency(data.invoice.totalAmount)}
                </p>
              </CardContent>
            </Card>
          )}

          <Card>
            <CardHeader>
              <CardTitle>{t('order.retailer')}</CardTitle>
            </CardHeader>
            <CardContent className="space-y-1 text-sm">
              <p className="font-medium">{data.retailer.shopName}</p>
              <p className="text-muted-foreground">{data.retailer.code} · {data.retailer.phone}</p>
              {data.retailer.gstin && <p className="font-mono text-xs">{data.retailer.gstin}</p>}
              {data.deliveryAddress && (
                <p className="mt-2 text-xs text-muted-foreground">
                  {data.deliveryAddress.addressLine1}
                  {data.deliveryAddress.addressLine2 && `, ${data.deliveryAddress.addressLine2}`}
                  <br />
                  {data.deliveryAddress.city} — {data.deliveryAddress.pincode}
                </p>
              )}
              <p className="mt-2 border-t border-border pt-2 text-xs text-muted-foreground">
                {t('od.placedBy', { name: data.placedBy.name })}
                {data.salesExecutive && ` · ${data.salesExecutive.user.name}`}
              </p>
            </CardContent>
          </Card>
        </div>
      </div>

      <Dialog open={cancelOpen} onOpenChange={setCancelOpen}>
        <DialogContent size="sm">
          <DialogHeader>
            <DialogTitle>{t('od.cancelTitle', { number: data.orderNumber })}</DialogTitle>
            <DialogDescription>
              {needsPhysicalConfirm
                ? data.cancellation?.message
                : isClosed
                ? t('od.alreadyClosed')
                : ['DISPATCHED', 'OUT_FOR_DELIVERY'].includes(data.status)
                  ? t('od.stockReturns')
                  : t('od.noStockLeft')}
            </DialogDescription>
          </DialogHeader>
          <DialogBody>
            <Field label={t('od.reason')} htmlFor="cancel-reason" hint={t('od.reasonHint')}>
              <Input
                id="cancel-reason"
                value={cancelReason}
                onChange={(event) => setCancelReason(event.target.value)}
                placeholder={t('od.reasonPlaceholder')}
              />
            </Field>
            {needsPhysicalConfirm && (
              <>
                <div className="mt-3 rounded-md border border-border">
                  <p className="border-b border-border bg-muted/50 px-3 py-1.5 text-xs font-medium text-muted-foreground">Stock that cancelling puts back (whole order, once)</p>
                  <ul className="px-3 py-2 text-sm">
                    {(data.cancellation?.restoreLines ?? []).map((l, i) => (
                      <li key={i} className="flex justify-between gap-3"><span>{l.product}</span><span className="tabular">+{l.qty} {l.unit}</span></li>
                    ))}
                  </ul>
                </div>
                {legacyReasonShort && (
                  <p className="mt-2 text-xs text-muted-foreground">Reason required: why the order is cancelled and how the goods were counted (at least {legacyReasonMin} characters).</p>
                )}
                <label className="mt-3 flex items-start gap-2 text-sm">
                  <input
                    type="checkbox" className="mt-0.5" checked={physicalReturnConfirmed}
                    onChange={(event) => setPhysicalReturnConfirmed(event.target.checked)}
                  />
                  <span>I have counted these goods at the godown: all of them are physically back.</span>
                </label>
              </>
            )}
          </DialogBody>
          <DialogFooter>
            <Button variant="outline" onClick={() => setCancelOpen(false)}>{t('od.keep')}</Button>
            <Button
              variant="destructive"
              loading={transition.isPending}
              disabled={needsPhysicalConfirm && (!physicalReturnConfirmed || legacyReasonShort)}
              onClick={() => transition.mutate({ status: 'CANCELLED', remarks: cancelReason, physicalReturnConfirmed: needsPhysicalConfirm ? physicalReturnConfirmed : undefined })}
            >
              {t('od.cancelOrder')}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      {isExecutive && (
        <RateChangeRequestDialog
          open={rateRequestItem !== null}
          onOpenChange={(open) => { if (!open) setRateRequestItem(null); }}
          orderId={data.id}
          item={rateRequestItem}
        />
      )}
    </>
  );
}

/** One line's rate-request state — see RateChangeRequestController.php for
 *  the rules this only ever reflects, never enforces client-side. */
function RateRequestCell({
  request,
  orderPending,
  onRequest,
}: {
  request: RateChangeRequestRow | null;
  orderPending: boolean;
  onRequest: () => void;
}) {
  if (request === null) {
    return orderPending ? (
      <Button size="sm" onClick={onRequest}>
        <IndianRupee className="size-3.5" /> {translate('od.requestRate')}
      </Button>
    ) : (
      <span className="text-xs text-muted-foreground">—</span>
    );
  }

  if (request.status === 'APPROVED') {
    return (
      <div className="text-xs">
        <Badge tone="success">{translate('od.rateApproved')}</Badge>
        <p className="mt-1 text-muted-foreground">
          {formatCurrency(request.originalRate)} → <span className="font-medium text-foreground">{formatCurrency(request.requestedRate)}</span>
        </p>
      </div>
    );
  }

  if (request.status === 'PENDING') {
    return (
      <div className="text-xs">
        <Badge tone="warning">{translate('od.ratePending')}</Badge>
        <p className="mt-1 text-muted-foreground">
          {formatCurrency(request.originalRate)} → {formatCurrency(request.requestedRate)}
        </p>
      </div>
    );
  }

  // REJECTED
  return (
    <div className="text-xs">
      <Badge tone="danger">{translate('od.rateRejected')}</Badge>
      <p className="mt-1 text-muted-foreground">
        {formatCurrency(request.originalRate)} → {formatCurrency(request.requestedRate)}
      </p>
      {request.remarks && <p className="mt-0.5 text-muted-foreground">"{request.remarks}"</p>}
      {orderPending && (
        <Button size="sm" className="mt-1.5" onClick={onRequest}>
          <IndianRupee className="size-3.5" /> Request again
        </Button>
      )}
    </div>
  );
}

function Line({ label, value }: { label: string; value: string }) {
  return (
    <div className="flex justify-between">
      <span className="text-muted-foreground">{label}</span>
      <span className="tabular">{value}</span>
    </div>
  );
}
