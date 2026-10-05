import { formatCurrency } from '@sfa/shared';
import { Copy } from 'lucide-react';
import * as React from 'react';
import { Button } from '@/components/ui';
import { buildUpiUri, copyText, qrModules } from '@/lib/upiQr';
import type { DeliveryQuote } from '@/types/driverPortal';

/**
 * P21 — shown on the Delivered screen when the driver picks UPI: the BUSINESS's UPI QR (from Admin → payment settings,
 * this tenant only), payee name and UPI ID with a Copy button. A payment-request display for the customer's phone, not
 * a scanner, and it never marks anything paid or verified — the driver still records the amount (and optional UPI
 * reference) exactly as before, labelled "not checked with the bank".
 */
export function UpiPayPanel({ upi, amount, orderNumber }: {
  upi: DeliveryQuote['upi'];
  /** The validated amount being collected now, or null while the typed amount is not valid. */
  amount: string | null;
  orderNumber: string;
}) {
  const inputRef = React.useRef<HTMLInputElement>(null);
  const [copyState, setCopyState] = React.useState<'idle' | 'copied' | 'manual'>('idle');

  if (!upi || !upi.configured || !upi.upiId || !upi.payeeName) {
    return (
      <div role="alert" className="rounded-md border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900 dark:border-amber-800 dark:bg-amber-950 dark:text-amber-200" data-testid="upi-not-configured">
        Business UPI details are not configured—contact Admin
      </div>
    );
  }

  const uri = buildUpiUri({ upiId: upi.upiId, payeeName: upi.payeeName, amount, note: orderNumber });
  const modules = amount !== null ? qrModules(uri) : null;
  const n = modules?.length ?? 0;
  const quiet = 4;

  return (
    <div className="space-y-3 rounded-lg border border-border p-3" data-testid="upi-panel">
      <div className="text-center">
        <p className="text-xs uppercase tracking-wide text-muted-foreground">Pay to</p>
        <p className="text-base font-semibold" data-testid="upi-payee">{upi.payeeName}</p>
      </div>
      {modules ? (
        // Capped by screen height too, so the whole code stays visible (and scannable) on a phone held sideways.
        <div className="mx-auto w-full max-w-[min(240px,40vh)]">
          <svg
            viewBox={`0 0 ${n + quiet * 2} ${n + quiet * 2}`}
            className="h-auto w-full rounded bg-white"
            role="img"
            aria-label={`UPI QR code to pay ${formatCurrency(Number(amount))} to ${upi.payeeName}`}
            data-testid="upi-qr"
            data-upi-uri={uri}
            shapeRendering="crispEdges"
          >
            <rect width="100%" height="100%" fill="#fff" />
            <path
              fill="#000"
              d={modules.flatMap((row, r) => row.map((dark, c) => (dark ? `M${c + quiet} ${r + quiet}h1v1h-1z` : ''))).join('')}
            />
          </svg>
          <p className="mt-1 text-center text-sm font-semibold" data-testid="upi-qr-amount">{formatCurrency(Number(amount))}</p>
        </div>
      ) : (
        <p className="text-center text-sm text-muted-foreground">Enter a valid amount to show the QR code.</p>
      )}
      <div>
        <label htmlFor="upi-id-text" className="text-xs text-muted-foreground">UPI ID</label>
        <div className="mt-1 flex gap-2">
          <input
            id="upi-id-text" ref={inputRef} readOnly value={upi.upiId} data-testid="upi-id"
            className="h-11 min-w-0 flex-1 rounded-md border border-input bg-muted/40 px-3 font-mono text-sm"
            onFocus={(e) => e.currentTarget.select()}
          />
          <Button type="button" variant="outline" className="h-11 shrink-0" onClick={async () => setCopyState(await copyText(upi.upiId!, inputRef.current))}>
            <Copy className="size-4" /> Copy UPI ID
          </Button>
        </div>
        {copyState === 'copied' && <p className="mt-1 text-xs text-success" role="status">UPI ID copied.</p>}
        {copyState === 'manual' && <p className="mt-1 text-xs text-muted-foreground" role="status">Copy isn't available here — the UPI ID is selected; press and hold it to copy.</p>}
      </div>
      <p className="text-xs text-muted-foreground">
        The customer scans this with their own UPI app. Showing or scanning it does not record or confirm payment — after
        they pay, enter the amount received below.
      </p>
    </div>
  );
}
