import { formatCurrency, formatNumber } from '@sfa/shared';

import { useInfiniteQuery, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';

import { ArrowLeft, ImageOff, Minus, Plus, Search, ShoppingCart, Trash2 } from 'lucide-react';

import * as React from 'react';

import { useNavigate } from 'react-router-dom';

import { toast } from 'sonner';

import {

  Badge, Button, Card, CardContent, CardHeader, CardTitle, EmptyState, Field, Input,

  LoadingBlock, PageHeader,

} from '@/components/ui';

import { RetailerCreateDialog, type CreatedRetailer } from '@/components/retailers/RetailerCreateDialog';

import { useDebounced } from '@/hooks/useListParams';

import { useOptions } from '@/hooks/useOptions';

import { apiErrorCode, apiGet, apiList, apiPost, resolveImageUrl, submitErrorMessage } from '@/lib/api';

import {
  StaleSubmissionError, clearSubmissionKey, startNewSubmission, submissionKeyFor, submissionOwner,
} from '@/lib/submissionKey';

import { clearDraft, loadDraft, saveDraft } from '@/lib/submissionDraft';

import { translate, useT } from '@/i18n';

import { useAuth } from '@/store/auth';



interface ProductOption {

  id: string;

  sku: string;

  name: string;

  imageUrl: string | null;

  retailerPrice: number;

  mrp: number;

  weightKg: number;

  volumeLtr: number;

  stockQty: number;

  minOrderQty: number;

  isTaxInclusive: boolean;

  packSize: number;

  bagSizeKg: number | null;

  bagSizePieces: number | null;

  unit: { code: string } | null;

  taxRate: { rate: number } | null;

}





/** P30 — an order whose "Place order" answer was lost, kept for this tab until the server confirms it (lib/submissionDraft). */
interface OrderDraft {

  retailerId: string;

  notes: string;

  lines: CartLine[];

}



interface CartLine {

  product: ProductOption;

  quantity: number;

}

type OrderStage =
  | 'SELECT_RETAILER'
  | 'PRODUCT_SELECTION'
  | 'REVIEW';

/**
 * Shape of the full retailer record returned by `GET /retailers/:id`.
 *
 * Field names mirror the API exactly (shopName, ownerName, phone, addresses…);
 * the `/retailers/options` endpoint only returns id + label + credit, so the
 * owner's contact and address have to come from this detail call.
 */
interface RetailerAddress {
  addressLine1: string;
  addressLine2?: string | null;
  city: string;
  stateCode: string;
  pincode: string;
  landmark?: string | null;
  isDefault?: boolean;
}

interface RetailerDetail {
  id: string;
  shopName: string;
  ownerName: string | null;
  phone: string;
  code?: string | null;
  creditLimit: number;
  /** Lifetime, never-decreasing total of delivered value — NOT live debt; do not subtract this from
   * creditLimit (that was the bug). Kept only because the API still sends it; unused below. */
  outstandingAmount: number;
  /** What this shop actually still owes right now, computed server-side — RetailerExposure's own docblock
   * has the calculation. Absent on a backend from before this fix (2026-09-22); when absent, the credit
   * warning box below is hidden entirely rather than falling back to `creditLimit - outstandingAmount`
   * (the removed, incorrect client calculation) or showing NaN. */
  creditExposure?: number;
  addresses?: RetailerAddress[];
}



/**

 * Quantity box for a cart/picker line.
 *
 * A plain controlled `<input value={quantity} onChange={...}>` cannot ever
 * show an empty box: the instant the user backspaces the last digit,
 * `Number('')` resolves to 0/NaN, the parent clamps or filters it right
 * back to a real number, and the re-render snaps the digit back before the
 * user can type a replacement. This keeps its own draft string, separate
 * from the committed quantity, so "" is a valid mid-edit state — the
 * committed value only updates once, on blur/Enter, after validation.
 */
function QuantityField({
  value,
  min,
  max,
  onCommit,
  className,
  ariaLabel,
}: {
  value: number;
  min: number;
  max: number;
  onCommit: (next: number) => void;
  className?: string;
  ariaLabel: string;
}) {
  const [draft, setDraft] = React.useState(String(value));
  const focused = React.useRef(false);

  // Follow external changes (the +/- buttons, or another control touching
  // the same line) — but only while this field isn't the one being edited,
  // or a keystroke-driven re-render would overwrite what's mid-type.
  React.useEffect(() => {
    if (!focused.current) setDraft(String(value));
  }, [value]);

  function commit() {
    const parsed = Number(draft);

    // Empty, non-numeric, zero or negative: nothing valid was entered, so
    // this must not reach order state or be submittable — revert to the
    // last committed quantity rather than the line silently vanishing or
    // an invalid amount going out. Unchanged rule, not a new one: the API
    // has always required a positive quantity.
    if (draft.trim() === '' || Number.isNaN(parsed) || parsed <= 0) {
      setDraft(String(value));
      return;
    }

    const clamped = Math.min(max, Math.max(min, parsed));
    setDraft(String(clamped));
    if (clamped !== value) onCommit(clamped);
  }

  return (
    <Input
      type="text"
      inputMode="decimal"
      className={className}
      value={draft}
      onFocus={() => { focused.current = true; }}
      onChange={(event) => {
        const next = event.target.value;
        // Digits with at most one decimal point — same shape the system
        // already accepted before this fix (nothing upstream restricts KG
        // vs PCS/BAG at this field today), just without blocking the
        // keystrokes that produce it along the way.
        if (next === '' || /^\d*\.?\d*$/.test(next)) setDraft(next);
      }}
      onBlur={() => { focused.current = false; commit(); }}
      onKeyDown={(event) => {
        if (event.key === 'Enter') event.currentTarget.blur();
      }}
      aria-label={ariaLabel}
    />
  );
}

/**

 * Order capture.

 *

 * Totals are computed client-side for immediate feedback, but the server

 * recomputes everything on submit — prices, tax and stock are all re-read

 * there. This preview is a convenience, never the source of truth; a stale

 * price in the browser must not become the price on the invoice.

 */

export function NewOrderPage() {

  const t = useT();

  const navigate = useNavigate();

  const queryClient = useQueryClient();

  const user = useAuth((state) => state.user);

  const isRetailer = user?.role === 'RETAILER';

  const owner = submissionOwner(user);

  // P30 — after a crash screen, a reload or coming back, an order whose save was not confirmed is offered back as it
  // was (Review step) with a notice; nothing is sent until the person taps Place order again (same submission key).
  const [restoredDraft] = React.useState(() => {
    const draft = loadDraft<OrderDraft>('order', owner);
    return draft && draft.lines.length > 0 ? draft : null;
  });

  // 'restored': offered back after a crash/reload; 'stale': its key expired — check first, then an explicit choice to place it as new
  const [draftNotice, setDraftNotice] = React.useState<'none' | 'restored' | 'stale'>(restoredDraft !== null ? 'restored' : 'none');



  const [retailerId, setRetailerId] = React.useState(restoredDraft?.retailerId ?? (isRetailer ? (user?.retailerId ?? '') : ''));

  const [retailerSearch, setRetailerSearch] = React.useState('');

  const [retailerCreateOpen, setRetailerCreateOpen] = React.useState(false);

  const [search, setSearch] = React.useState('');

  const [notes, setNotes] = React.useState(restoredDraft?.notes ?? '');

  const [lines, setLines] = React.useState<CartLine[]>(restoredDraft?.lines ?? []);

  const [stage, setStage] = React.useState<OrderStage>(restoredDraft ? 'REVIEW' : 'SELECT_RETAILER');


  const debouncedSearch = useDebounced(search);



  // Complete list, not a page of it — a salesperson must be able to find any

  // of their shops, including the 101st.

  const retailers = useOptions('/retailers', { enabled: !isRetailer });

  const debouncedRetailerSearch = useDebounced(retailerSearch);

  // Client-side filter over the complete list above — /retailers/options
  // already returns everything, so there's nothing to ask the server for.
  const filteredRetailers = React.useMemo(() => {
    const term = debouncedRetailerSearch.trim().toLowerCase();
    const all = retailers.data ?? [];

    if (term === '') return all;

    return all.filter(
      (row) => row.label.toLowerCase().includes(term) || (row.sublabel ?? '').toLowerCase().includes(term),
    );
  }, [retailers.data, debouncedRetailerSearch]);

  // A new search term shows a new list, so start it from its first match —
  // otherwise a list scrolled down for the previous term opens part-way
  // through the new results. Only the list scrolls; the page stays put.
  const retailerListRef = React.useRef<HTMLDivElement>(null);

  React.useLayoutEffect(() => {
    if (retailerListRef.current) retailerListRef.current.scrollTop = 0;
  }, [debouncedRetailerSearch]);

  const selectedRetailerOption = (retailers.data ?? []).find((row) => row.id === retailerId);

  // The options endpoint returns only id + label + credit, so the owner's
  // name, mobile and address are fetched from the full record instead.
  const retailerDetail = useQuery({
    queryKey: ['retailer', 'detail', retailerId],
    queryFn: () => apiGet<RetailerDetail>(`/retailers/${retailerId}`),
    enabled: Boolean(retailerId),
    staleTime: 30_000,
  });



  // A full page at a time, loaded on demand: 56 active products already
  // exceeds the old fixed perPage of 25, so anything past that row was
  // simply invisible unless the exact name was typed into search. A new
  // search term is a new queryKey, so pagination starts fresh automatically.
  const products = useInfiniteQuery({

    queryKey: ['products', 'order-catalogue', debouncedSearch],

    queryFn: ({ pageParam }) => apiList<ProductOption>('/products', {

      perPage: 25, isActive: true, page: pageParam, ...(debouncedSearch ? { search: debouncedSearch } : {}),

    }),

    initialPageParam: 1,

    getNextPageParam: (lastPage) =>
      lastPage.meta.page < lastPage.meta.totalPages ? lastPage.meta.page + 1 : undefined,

    staleTime: 30_000,

  });

  const productList = React.useMemo(
    () => products.data?.pages.flatMap((page) => page.data) ?? [],
    [products.data],
  );



  // P29b — what this order is (shop, lines, note). The same order entered again — after a lost answer, a failed
  // screen or a reload — has the same fingerprint, so it carries the same submission key and the server answers with
  // the order already placed instead of placing it twice.
  const orderFingerprint = (): string => JSON.stringify([
    retailerId,
    notes || null,
    lines.map((line) => [line.product.id, String(line.quantity)]).sort(),
  ]);



  const placeOrder = useMutation({

    mutationFn: (fingerprint: string) => {

      // first, so an expired earlier try stops here (StaleSubmissionError) instead of being sent as a new order
      const submissionKey = submissionKeyFor('order', fingerprint, owner);

      // kept until the server confirms, so a crash or reload cannot lose what was being placed
      saveDraft<OrderDraft>('order', owner, { retailerId, notes, lines });

      return apiPost<{ id: string; orderNumber: string; replayed?: boolean }>('/orders', {

      retailerId,

      notes: notes || null,

      items: lines.map((line) => ({ productId: line.product.id, quantity: line.quantity })),

      submissionKey,

      });

    },

    onSuccess: async (order, fingerprint) => {

      clearSubmissionKey('order', fingerprint, owner);

      clearDraft('order');

      setDraftNotice('none');

      if (order.replayed) {

        toast.success(translate('order.alreadyPlaced', { number: order.orderNumber }));

      } else {

        toast.success(translate('order.placed', { number: order.orderNumber }));

      }

      await queryClient.invalidateQueries({ queryKey: ['orders'] });

      await queryClient.invalidateQueries({ queryKey: ['dashboard'] });

      navigate(`/orders/${order.id}`);

    },

    onError: (error, fingerprint) => {

      if (error instanceof StaleSubmissionError) {
        // kept as it is, never sent: only the explicit choice in the notice starts a new submission
        saveDraft<OrderDraft>('order', owner, { retailerId, notes, lines });
        setDraftNotice('stale');
        toast.error(translate('order.staleBody', { confirm: translate('order.staleConfirm') }));
        return;
      }

      if (apiErrorCode(error) === 'SUBMISSION_KEY_REUSED') clearSubmissionKey('order', fingerprint, owner);

      toast.error(submitErrorMessage(error, translate('order.place'), translate('nav.orders')));

    },

  });



  // Quantity chosen in the picker's stepper for a product *not yet* in the
  // cart — the stepper needs somewhere to hold that number before "Add" is
  // tapped, since `lines` has no entry for the product yet to write it into.
  const [pendingQty, setPendingQty] = React.useState<Record<string, number>>({});

  function addLine(product: ProductOption, quantity: number) {

    setLines((current) => {

      const existing = current.find((line) => line.product.id === product.id);



      // Already in cart — the picker's stepper for this row *is* editing
      // the cart quantity directly (see currentQty below), so tapping Add
      // again sets that quantity rather than layering another increment on
      // top of it.

      if (existing) {

        return current.map((line) =>

          line.product.id === product.id ? { ...line, quantity } : line,

        );

      }



      return [...current, { product, quantity }];

    });

    setPendingQty((current) => {
      const { [product.id]: _discard, ...rest } = current;
      return rest;
    });

  }



  function setQuantity(productId: string, quantity: number) {

    setLines((current) =>

      current

        .map((line) => (line.product.id === productId ? { ...line, quantity } : line))

        .filter((line) => line.quantity > 0),

    );

  }



  // Mirrors lib/gst.ts: an inclusive price has the tax backed OUT of it, not

  // added on top.

  const totals = lines.reduce(

    (sum, line) => {

      const gross = line.quantity * line.product.retailerPrice;

      const rate = line.product.taxRate?.rate ?? 0;

      const taxable = line.product.isTaxInclusive ? (gross * 100) / (100 + rate) : gross;

      const tax = taxable * (rate / 100);



      return {

        gross: sum.gross + (line.product.isTaxInclusive ? gross : gross + tax),

        taxable: sum.taxable + taxable,

        tax: sum.tax + tax,

        weight: sum.weight + line.quantity * line.product.weightKg,

        volume: sum.volume + line.quantity * line.product.volumeLtr,

        units: sum.units + line.quantity,

      };

    },

    { gross: 0, taxable: 0, tax: 0, weight: 0, volume: 0, units: 0 },

  );



  const selectedRetailer = retailerDetail.data;

  const primaryAddress =
    selectedRetailer?.addresses?.find((address) => address.isDefault) ??
    selectedRetailer?.addresses?.[0];
  const addressText = primaryAddress
    ? [primaryAddress.addressLine1, primaryAddress.addressLine2, primaryAddress.city, primaryAddress.stateCode, primaryAddress.pincode]
        .filter(Boolean)
        .join(', ')
    : null;

  const creditLimit = Number(selectedRetailer?.creditLimit ?? 0);

  // creditExposure (2026-09-22): what this shop actually still owes right now, computed server-side — see
  // RetailerDetail's own doc. This box shows only when a limit is set AND the field is present; on a
  // backend from before this fix it is simply absent, and this box does not render at all — never a client
  // recomputation of `creditLimit - outstandingAmount` (that was the bug: outstandingAmount only ever
  // grows), never NaN, never an invented "no debt". The real check always happens server-side regardless.
  const showCreditCheck = selectedRetailer !== undefined && creditLimit > 0
    && typeof selectedRetailer.creditExposure === 'number';
  const creditRemaining = showCreditCheck ? creditLimit - (selectedRetailer!.creditExposure as number) : null;

  const overCredit = showCreditCheck && totals.gross > (creditRemaining ?? 0);

  /** Where a step sits relative to the current stage, for the indicator. */
  const stepStatus = (target: OrderStage): 'complete' | 'active' | 'upcoming' => {
    const seq: OrderStage[] = ['SELECT_RETAILER', 'PRODUCT_SELECTION', 'REVIEW'];
    const current = seq.indexOf(stage);
    const targetIndex = seq.indexOf(target);
    if (targetIndex < current) return 'complete';
    if (targetIndex === current) return 'active';
    return 'upcoming';
  };



  return (

    <>

      {/* P30 — an order whose save was not confirmed, offered back; nothing is sent until Place order is tapped again. */}
      {draftNotice !== 'none' && (
        <div role="status" className="mb-4 rounded-md border border-warning/40 bg-warning/10 p-3 text-sm" data-testid="order-draft-notice">
          <p className="font-medium">{t('order.draftTitle')}</p>
          <p className="mt-1 text-muted-foreground">
            {draftNotice === 'stale' ? t('order.staleBody', { confirm: t('order.staleConfirm') }) : t('order.draftBody')}
          </p>
          <div className="mt-2 flex flex-wrap gap-2">
            <Button size="sm" variant="outline" className="h-11 sm:h-8" onClick={() => navigate('/orders')}>{t('order.draftCheck')}</Button>
            {draftNotice === 'stale' && (
              <Button
                size="sm"
                variant="outline"
                className="h-11 sm:h-8"
                loading={placeOrder.isPending}
                onClick={() => {
                  const fingerprint = orderFingerprint();
                  startNewSubmission('order', fingerprint, owner);
                  placeOrder.mutate(fingerprint);
                }}
              >
                {t('order.staleConfirm')}
              </Button>
            )}
            <Button
              size="sm"
              variant="ghost"
              className="h-11 sm:h-8"
              onClick={() => {
                clearDraft('order');
                setDraftNotice('none');
                setLines([]);
                setNotes('');
                setRetailerId(isRetailer ? (user?.retailerId ?? '') : '');
                setStage('SELECT_RETAILER');
              }}
            >
              {t('order.draftDiscard')}
            </Button>
          </div>
        </div>
      )}

      {/* Step indicator */}
      <div className="space-y-1 mb-4">
        {([
          { n: 1, label: t('order.stepRetailer'), key: 'SELECT_RETAILER' },
          { n: 2, label: t('order.stepProducts'), key: 'PRODUCT_SELECTION' },
          { n: 3, label: t('order.stepReview'), key: 'REVIEW' },
        ] as const).map(({ n, label, key }) => {
          const status = stepStatus(key);
          return (
            <div className="flex items-center gap-2" key={key}>
              <span
                className={
                  status === 'active' ? 'font-semibold'
                    : status === 'complete' ? 'text-muted-foreground'
                    : 'text-muted-foreground'
                }
              >
                {status === 'complete' ? '✓' : n}
              </span>
              <span className={status === 'active' ? 'font-medium' : 'text-muted-foreground'}>{label}</span>
            </div>
          );
        })}
      </div>

      {/* Step 1: pick a retailer (salesperson only). A logged-in RETAILER user
          already has their own retailerId and skips this selector.
          Search-and-list rather than a plain <select>: a native select has
          no room for a "not found — create it" action, and with a growing
          shop count scrolling a dropdown does not scale the way filtering
          a short typed term does. */}
      {stage === 'SELECT_RETAILER' && !isRetailer && (
        <Field label={t('order.retailer')} htmlFor="retailer-search" required className="mb-4">
          <div className="relative">
            <Search className="pointer-events-none absolute left-2.5 top-2.5 size-4 text-muted-foreground" />
            <Input
              id="retailer-search"
              className="pl-8"
              placeholder={selectedRetailerOption ? selectedRetailerOption.label : t('order.searchRetailerPlaceholder')}
              value={retailerSearch}
              onChange={(event) => setRetailerSearch(event.target.value)}
              aria-label={t('order.searchRetailers')}
            />
          </div>

          {/* One bordered box: only the list scrolls; the create action is a
              footer outside the scroll area, so it stays in view while
              scrolling, searching, loading or when nothing matches. */}
          <div className="mt-2 flex flex-col overflow-hidden rounded-md border border-border">
            <div ref={retailerListRef} className="max-h-56 overflow-y-auto overscroll-contain">
              {retailers.isLoading ? (
                <p className="p-3 text-sm text-muted-foreground">{t('order.loadingRetailers')}</p>
              ) : filteredRetailers.length === 0 ? (
                <p className="p-3 text-sm text-muted-foreground">
                  {retailerSearch.trim() === '' ? t('order.noRetailers') : t('order.noShopMatches', { search: retailerSearch.trim() })}
                </p>
              ) : (
                <ul className="divide-y divide-border">
                  {filteredRetailers.map((row) => (
                    <li key={row.id}>
                      <button
                        type="button"
                        onClick={() => {
                          setRetailerId(row.id);
                          setRetailerSearch('');
                        }}
                        className={`flex w-full items-center justify-between gap-2 px-3 py-2.5 text-left text-sm transition-colors hover:bg-muted ${
                          row.id === retailerId ? 'bg-primary/5 font-medium' : ''
                        }`}
                      >
                        <span className="truncate">{row.label}</span>
                        {row.sublabel && (
                          <span className="shrink-0 text-xs text-muted-foreground">{row.sublabel}</span>
                        )}
                      </button>
                    </li>
                  ))}
                </ul>
              )}
            </div>

            {/* Always reachable, not only once a search comes up empty —
                the shop the executive wants may simply not exist yet
                and they should not have to type a doomed search first. */}
            <button
              type="button"
              onClick={() => setRetailerCreateOpen(true)}
              className="flex w-full shrink-0 items-center gap-1.5 border-t border-border bg-background px-3 py-2.5 text-left text-sm font-medium text-primary hover:bg-primary/5"
            >
              <Plus className="size-4 shrink-0" />
              {t('order.createRetailer')}
            </button>
          </div>
        </Field>
      )}

      <RetailerCreateDialog
        open={retailerCreateOpen}
        onOpenChange={setRetailerCreateOpen}
        onCreated={(created: CreatedRetailer) => {
          // Refreshes the options list this same picker reads from — a
          // different query key/cache than the CRUD invalidation the dialog
          // already does, since this screen reads via useOptions, not the
          // paginated /retailers list RetailersPage uses.
          void queryClient.invalidateQueries({ queryKey: ['options', '/retailers'] });
          setRetailerId(created.id);
          setRetailerSearch('');
          setRetailerCreateOpen(false);
        }}
      />

      {/* Selected retailer summary — shown while picking the shop, before Take Order */}
      {stage === 'SELECT_RETAILER' && selectedRetailer && (
        <div className="space-y-2 mb-4">

          <div className="flex items-center gap-2">

            <span className="font-medium">{t('order.shopName')}</span>
            <span>{selectedRetailer.shopName}</span>

          </div>

          {selectedRetailer.ownerName && (
            <div className="flex items-center gap-2">

              <span className="font-medium">{t('order.owner')}</span>
              <span>{selectedRetailer.ownerName}</span>

            </div>
          )}

          <div className="flex items-center gap-2">

            <span className="font-medium">{t('order.mobile')}</span>
            <span>{selectedRetailer.phone}</span>

          </div>

          {addressText && (
            <div className="flex items-center gap-2">

              <span className="font-medium">{t('order.address')}</span>
              <span>{addressText}</span>

            </div>
          )}

        </div>
      )}


      <PageHeader

        title={t('order.title')}

        description={t('order.description')}

        actions={

          <>

            <Button variant="outline" onClick={() => navigate('/orders')}>

              <ArrowLeft /> {t('common.back')}

            </Button>

            {stage === 'SELECT_RETAILER' && (
              <Button
                className="w-full sm:w-auto sm:ml-auto"
                disabled={!selectedRetailer || placeOrder.isPending}
                onClick={() => setStage('PRODUCT_SELECTION')}
              >
                {t('order.takeOrder')}
              </Button>
            )}

          </>

        }

      />



      {stage === 'PRODUCT_SELECTION' && (
        <>

          {/* Compact selected retailer summary */}
          <div className="rounded-md border p-3 mb-4 space-y-1 text-sm">
            <div className="flex items-center justify-between gap-2">
              <span className="font-medium">{selectedRetailer?.shopName}</span>
              <Button variant="outline" size="sm" className="h-11 sm:h-8" onClick={() => setStage('SELECT_RETAILER')}>
                {t('order.changeRetailer')}
              </Button>
            </div>
            {selectedRetailer?.ownerName && (
              <div className="text-muted-foreground">{t('order.owner')} {selectedRetailer.ownerName}</div>
            )}
            <div className="text-muted-foreground">{t('order.mobile')} {selectedRetailer?.phone}</div>
            {addressText && <div className="text-muted-foreground break-words">{t('order.address')} {addressText}</div>}
          </div>

          <div className="grid gap-4 xl:grid-cols-3">

        {/* ---- Catalogue ---- */}

        <div className="space-y-4 xl:col-span-2">

          <Card>

            <CardHeader>

              <CardTitle>{t('order.catalogue')}</CardTitle>

            </CardHeader>

            <CardContent className="space-y-3">

              <div className="relative">

                <Search className="pointer-events-none absolute left-2.5 top-2.5 size-4 text-muted-foreground" />

                <Input

                  className="pl-8"

                  placeholder={t('order.searchCataloguePlaceholder')}

                  value={search}

                  onChange={(event) => setSearch(event.target.value)}

                  aria-label={t('order.searchCatalogue')}

                />

              </div>



              {products.isLoading ? (

                <LoadingBlock />

              ) : productList.length === 0 ? (

                <EmptyState title={t('order.noProducts')} description={t('order.noProductsHint')} />

              ) : (

                <ul className="divide-y divide-border">

                  {productList.map((product) => {

                    const inCart = lines.find((line) => line.product.id === product.id);
                    const outOfStock = product.stockQty <= 0;
                    const minQty = Math.max(1, product.minOrderQty);
                    const maxQty = product.stockQty > 0 ? product.stockQty : minQty;
                    const currentQty = inCart ? inCart.quantity : (pendingQty[product.id] ?? minQty);

                    /*
                     * Packing info, informational only — read straight from the
                     * product master, never computed or converted here (never
                     * touches BagCalculator/incentive logic). Only one of
                     * these three is ever real for a given product today
                     * (every live product is KG-unit; bagSizePieces and
                     * packSize > 1 exist nowhere in the catalogue yet), but
                     * all three are handled for whenever that changes. A
                     * configured-but-zero/blank value is "not set", never
                     * shown as a misleading 0.
                     */
                    const packingInfo =
                      product.unit?.code === 'KG' && product.bagSizeKg
                        ? t('order.bagSizeKg', { n: formatNumber(product.bagSizeKg, 0) })
                        : product.unit?.code === 'PCS' && product.bagSizePieces
                          ? t('order.piecesPerBag', { n: formatNumber(product.bagSizePieces, 0) })
                          : product.packSize > 1
                            ? t('order.packSize', { n: formatNumber(product.packSize, 0) })
                            : null;

                    // Both the +/- buttons and the typed field funnel through
                    // here so "the number shown" and "the number Add uses"
                    // can never drift apart: before adding, this is the only
                    // place that quantity lives; after adding, it's the same
                    // update the cart-line editor further down the page uses.
                    function setPickerQuantity(next: number) {
                      if (inCart) {
                        setLines((current) =>
                          current.map((line) =>
                            line.product.id === product.id ? { ...line, quantity: next } : line,
                          ),
                        );
                      } else {
                        setPendingQty((current) => ({ ...current, [product.id]: next }));
                      }
                    }

                    return (
                      <li key={product.id} className="flex flex-col gap-2 py-2.5 sm:flex-row sm:items-center sm:gap-3">
                        {/* Row 1 on mobile (image + details); `sm:contents` drops this
                            wrapper on desktop so its children rejoin the single row. */}
                        <div className="flex min-w-0 items-center gap-2.5 sm:contents">
                          <span className="grid size-12 shrink-0 place-items-center overflow-hidden rounded-md border border-border bg-muted/40">
                            {product.imageUrl ? (
                              <img
                                src={resolveImageUrl(product.imageUrl)}
                                alt=""
                                loading="lazy"
                                className="size-full object-contain"
                                onError={(event) => {
                                  const target = event.currentTarget as HTMLImageElement;
                                  target.style.display = 'none';
                                  target.nextElementSibling?.classList.remove('hidden');
                                }}
                              />
                            ) : null}
                            <ImageOff
                              className={`size-4 text-muted-foreground/40 ${product.imageUrl ? 'hidden' : ''}`}
                              aria-hidden
                            />
                          </span>
                          <div className="min-w-0 flex-1">
                            <p className="truncate text-sm font-medium">{product.name}</p>
                            {/* SKU repeats the name for most of the catalogue today — showing
                                it twice reads as broken, so it only appears when it differs. */}
                            <p className="truncate text-xs text-muted-foreground">
                              {product.sku !== product.name && `${product.sku} · `}
                              {formatCurrency(product.retailerPrice)} ·{' '}
                              {formatNumber(product.weightKg, 3)} KG
                              {product.taxRate && ` · GST ${product.taxRate.rate}%`}
                              {' · '}
                              <span className={outOfStock ? 'font-medium text-destructive' : ''}>
                                {outOfStock ? t('order.outOfStock') : t('order.inStock', { n: formatNumber(product.stockQty) })}
                              </span>
                            </p>
                            {packingInfo && (
                              <p className="truncate text-xs text-muted-foreground">{packingInfo}</p>
                            )}
                          </div>
                        </div>

                        {/* Row 2 on mobile (quantity + Add); a normal shrink-0 flex item
                            on desktop, right after the details block. */}
                        <div className="flex items-center justify-between gap-2 sm:shrink-0">
                          <div className="flex items-center gap-2">
                            <Button
                              size="sm"
                              className="h-11 w-11 sm:h-8 sm:w-8"
                              variant="ghost"
                              disabled={outOfStock || currentQty <= minQty}
                              aria-label={t('order.decrease')}
                              onClick={() => setPickerQuantity(Math.max(minQty, currentQty - 1))}
                            >
                              <Minus />
                            </Button>
                            <QuantityField
                              className="h-7 w-16 text-center"
                              value={currentQty}
                              min={minQty}
                              max={maxQty}
                              onCommit={setPickerQuantity}
                              ariaLabel={t('order.quantityFor', { name: product.name })}
                            />
                            <Button
                              size="sm"
                              className="h-11 w-11 sm:h-8 sm:w-8"
                              variant="ghost"
                              disabled={outOfStock || currentQty >= maxQty}
                              aria-label={t('order.increase')}
                              onClick={() => setPickerQuantity(Math.min(maxQty, currentQty + 1))}
                            >
                              <Plus />
                            </Button>
                          </div>
                          <Button
                            size="sm"
                            className="h-11 sm:h-9"
                            variant={inCart ? 'secondary' : 'outline'}
                            disabled={outOfStock}
                            onClick={() => addLine(product, currentQty)}
                          >
                            <Plus /> {inCart ? `×${inCart.quantity}` : t('order.add')}
                          </Button>
                        </div>
                      </li>
                    );
                  })}
                </ul>

              )}



              {products.hasNextPage && (

                <Button

                  type="button"

                  variant="outline"

                  className="w-full"

                  loading={products.isFetchingNextPage}

                  onClick={() => void products.fetchNextPage()}

                >

                  {t('order.loadMoreProducts')}

                </Button>

              )}

            </CardContent>

          </Card>

        </div>



        {/* ---- Cart ---- */}

        <div className="space-y-4">

          <Card>

            <CardHeader>

              <CardTitle>{t('order.details')}</CardTitle>

            </CardHeader>

            <CardContent className="space-y-3">



              {showCreditCheck && (

                <div className={`rounded-md border p-2.5 text-xs ${

                  overCredit ? 'border-destructive/40 bg-destructive/10 text-destructive'

                    : 'border-border bg-muted/40 text-muted-foreground'

                }`}>

                  {t('order.creditRemaining')} <span className="font-medium">{formatCurrency(creditRemaining ?? 0)}</span>

                  {overCredit && <p className="mt-0.5 font-medium">{t('order.overCredit')}</p>}

                </div>

              )}



              <Field label={t('order.notes')} htmlFor="notes">

                <Input

                  id="notes"

                  value={notes}

                  onChange={(event) => setNotes(event.target.value)}

                  placeholder={t('order.notesPlaceholder')}

                  maxLength={1000}

                />

              </Field>

            </CardContent>

          </Card>



          <Card>

            <CardHeader>

              <CardTitle>{t('order.cart', { n: lines.length })}</CardTitle>

            </CardHeader>

            <CardContent className="p-0">

              {lines.length === 0 ? (

                <EmptyState

                  icon={<ShoppingCart className="size-7" />}

                  title={t('order.cartEmpty')}

                  description={t('order.cartEmptyHint')}

                />

              ) : (

                <ul className="divide-y divide-border">

                  {lines.map((line) => (

                    <li key={line.product.id} className="px-4 py-2.5">

                      <div className="flex items-start justify-between gap-2">

                        <div className="min-w-0">

                          <p className="truncate text-sm font-medium">{line.product.name}</p>

                          <p className="text-xs text-muted-foreground">

                            {formatCurrency(line.product.retailerPrice)} × {line.quantity}

                          </p>

                        </div>

                        <span className="shrink-0 text-sm font-medium tabular">

                          {formatCurrency(line.quantity * line.product.retailerPrice)}

                        </span>

                      </div>



                      <div className="mt-1.5 flex items-center gap-1">

                        <Button

                          size="icon"

                          variant="outline"

                          className="h-11 w-11 sm:size-7"

                          aria-label={t('order.decrease')}

                          onClick={() => setQuantity(line.product.id, line.quantity - 1)}

                        >

                          <Minus />

                        </Button>

                        <QuantityField

                          className="h-7 w-16 text-center"

                          value={line.quantity}

                          min={1}

                          // No max clamp here: an already-added line is allowed to exceed
                          // stock today (see the "Only N in stock" warning just below), so
                          // this preserves that — only the picker's pre-add stepper clamps.
                          max={Number.MAX_SAFE_INTEGER}

                          onCommit={(next) => setQuantity(line.product.id, next)}

                          ariaLabel={t('order.quantityFor', { name: line.product.name })}

                        />

                        <Button

                          size="icon"

                          variant="outline"

                          className="h-11 w-11 sm:size-7"

                          aria-label={t('order.increase')}

                          disabled={line.quantity >= line.product.stockQty}

                          onClick={() => setQuantity(line.product.id, line.quantity + 1)}

                        >

                          <Plus />

                        </Button>

                        <Button

                          size="icon"

                          variant="ghost"

                          className="ml-auto h-11 w-11 sm:size-7 text-destructive"

                          aria-label={t('order.remove', { name: line.product.name })}

                          onClick={() => setQuantity(line.product.id, 0)}

                        >

                          <Trash2 />

                        </Button>

                      </div>



                      {line.quantity > line.product.stockQty && (

                        <Badge tone="danger" className="mt-1.5">

                          {t('order.onlyInStock', { n: formatNumber(line.product.stockQty) })}

                        </Badge>

                      )}

                    </li>

                  ))}

                </ul>

              )}

            </CardContent>



            {lines.length > 0 && (

              <div className="space-y-1.5 border-t border-border p-4 text-sm">

                <div className="flex justify-between text-muted-foreground">

                  <span>{t('order.taxable')}</span>

                  <span className="tabular">{formatCurrency(totals.taxable)}</span>

                </div>

                <div className="flex justify-between text-muted-foreground">

                  <span>GST</span>

                  <span className="tabular">{formatCurrency(totals.tax)}</span>

                </div>

                <div className="flex justify-between border-t border-border pt-1.5 text-base font-semibold">

                  <span>{t('order.total')}</span>

                  <span className="tabular">{formatCurrency(totals.gross)}</span>

                </div>

                <div className="flex justify-between pt-1 text-xs text-muted-foreground">

                  <span>{t('order.units', { n: formatNumber(totals.units) })}</span>

                  <span>

                    {formatNumber(totals.weight, 3)} KG

                    {totals.volume > 0 && ` · ${formatNumber(totals.volume, 2)} L`}

                  </span>

                </div>

              </div>

            )}

          </Card>

        </div>

          <div className="mt-4">
            <Button
              className="w-full h-11 sm:h-9"
              disabled={lines.length === 0}
              onClick={() => setStage('REVIEW')}
            >
              {t('order.submit')}
            </Button>
          </div>

        </div>
        </>
      )}

      {stage === 'REVIEW' && (
        <div className="space-y-4">

          {/* Retailer being ordered from */}
          <Card>
            <CardHeader>
              <CardTitle>{t('order.retailer')}</CardTitle>
            </CardHeader>
            <CardContent className="space-y-1 text-sm">
              <div><span className="font-medium">{t('order.shopName')}</span> {selectedRetailer?.shopName}</div>
              {selectedRetailer?.ownerName && (
                <div><span className="font-medium">{t('order.owner')}</span> {selectedRetailer.ownerName}</div>
              )}
              <div><span className="font-medium">{t('order.mobile')}</span> {selectedRetailer?.phone}</div>
              {addressText && (
                <div><span className="font-medium">{t('order.address')}</span> {addressText}</div>
              )}
            </CardContent>
          </Card>

          {/* Selected products */}
          <Card>
            <CardHeader>
              <CardTitle>{t('order.items', { n: lines.length })}</CardTitle>
            </CardHeader>
            <CardContent className="p-0">
              <ul className="divide-y divide-border">
                {lines.map((line) => (
                  <li key={line.product.id} className="px-4 py-2.5 space-y-0.5">
                    <div className="flex items-start justify-between gap-2">
                      <div className="min-w-0">
                        <p className="truncate text-sm font-medium">{line.product.name}</p>
                        {line.product.sku && (
                          <p className="text-xs text-muted-foreground">{line.product.sku}</p>
                        )}
                      </div>
                      <span className="shrink-0 text-sm font-medium tabular">
                        {formatCurrency(line.quantity * line.product.retailerPrice)}
                      </span>
                    </div>
                    <div className="flex items-center justify-between text-xs text-muted-foreground">
                      <span>
                        {formatCurrency(line.product.retailerPrice)} × {line.quantity}
                        {line.product.taxRate && ` · GST ${line.product.taxRate.rate}%`}
                      </span>
                      <span>{t('order.units', { n: line.quantity })}</span>
                    </div>
                  </li>
                ))}
              </ul>
            </CardContent>
          </Card>

          {/* Totals — reuses the existing client-side totals */}
          <Card>
            <CardContent className="space-y-1.5 p-4 text-sm">
              <div className="flex justify-between text-muted-foreground">
                <span>{t('order.taxable')}</span>
                <span className="tabular">{formatCurrency(totals.taxable)}</span>
              </div>
              <div className="flex justify-between text-muted-foreground">
                <span>GST</span>
                <span className="tabular">{formatCurrency(totals.tax)}</span>
              </div>
              <div className="flex justify-between border-t border-border pt-1.5 text-base font-semibold">
                <span>{t('order.total')}</span>
                <span className="tabular">{formatCurrency(totals.gross)}</span>
              </div>
              <div className="flex justify-between pt-1 text-xs text-muted-foreground">
                <span>{t('order.units', { n: formatNumber(totals.units) })}</span>
                <span>{formatNumber(totals.weight, 3)} KG</span>
              </div>
            </CardContent>
          </Card>

          {/* Mobile-only dynamic summary */}
          <div className="rounded-md border p-3 text-sm xl:hidden">
            <div className="flex items-center justify-between">
              <span>{t('order.cart', { n: lines.length })}</span>
              <span className="font-semibold tabular">{formatCurrency(totals.gross)}</span>
            </div>
            <div className="text-xs text-muted-foreground">
              {t('order.units', { n: formatNumber(totals.units) })} • {formatNumber(totals.weight, 3)} KG
            </div>
          </div>

          {/* Actions */}
          <div className="flex flex-col gap-2 sm:flex-row">
            <Button
              variant="outline"
              className="flex-1 h-11 sm:h-9"
              onClick={() => setStage('PRODUCT_SELECTION')}
            >
              {t('order.edit')}
            </Button>
            <Button
              className="flex-1 h-11 sm:h-9"
              disabled={lines.length === 0 || placeOrder.isPending}
              loading={placeOrder.isPending}
              onClick={() => placeOrder.mutate(orderFingerprint())}
            >
              {t('order.place')}
            </Button>
          </div>

        </div>
      )}

    </>

  );

}
