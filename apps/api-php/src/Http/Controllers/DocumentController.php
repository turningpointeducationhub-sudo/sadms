<?php declare(strict_types=1);

namespace App\Http\Controllers;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\Request;
use App\Domain\DocumentBuilder;
use App\Domain\DocumentSellerSnapshot;
use App\Domain\InvoiceIssueSnapshot;

final class DocumentController
{
    public function invoice(Request $request, array $params): never
    {
        [$order, $items, $tenant, $retailer, $address] = $this->load($params['id']);

        $invoice = Database::selectOne('SELECT * FROM invoices WHERE order_id = :id', ['id' => $order['id']]);

        // An invoice exists only from dispatch onward. Generating one earlier
        // would create a tax document for goods that have not moved.
        if ($invoice === null) {
            throw HttpException::conflict('No invoice yet — a tax invoice is raised when the order is dispatched.');
        }

        // Document history (2026-09-22) — the seller details this invoice was actually issued with, frozen
        // at issuance. Falls back to the live tenant record only when no snapshot exists at all, which is
        // provably safe (see DocumentSellerSnapshot's own docblock) — never a silent fallback for a document
        // whose tenant record could have changed since.
        $snapshot = DocumentSellerSnapshot::find(Auth::tenantId(), 'INVOICE', $invoice['id']);
        $tenant = $snapshot ?? $tenant;

        // Buyer details and business date frozen at issue (2026-10-05). A legacy invoice with no snapshot keeps
        // rendering exactly as before: live retailer/address and its original printed date.
        [$retailer, $address, $invoice] = InvoiceIssueSnapshot::applyToDocument(
            InvoiceIssueSnapshot::find(Auth::tenantId(), $invoice['id']), $retailer, $address, $invoice);

        Audit::record('printed', 'invoice', $order['id'], 'Printed tax invoice ' . $invoice['invoice_number']);

        $this->stream(
            DocumentBuilder::taxInvoice($order, $items, $invoice, $tenant, $retailer, $address, self::legacyNote($snapshot)),
            str_replace('/', '-', $invoice['invoice_number']) . '.pdf',
            $request->query('download') === '1'
        );
    }

    public function purchaseOrder(Request $request, array $params): never
    {
        [$order, $items, $tenant, $retailer, $address] = $this->load($params['id']);

        Audit::record('printed', 'order', $order['id'], 'Printed purchase order ' . $order['order_number']);

        $this->stream(
            DocumentBuilder::purchaseOrder($order, $items, $tenant, $retailer, $address),
            str_replace('/', '-', $order['order_number']) . '-Bill.pdf',
            $request->query('download') === '1'
        );
    }

    public function challan(Request $request, array $params): never
    {
        [$order, $items, $tenant, $retailer, $address] = $this->load($params['id']);

        Audit::record('printed', 'order', $order['id'], 'Printed challan for ' . $order['order_number']);

        $this->stream(
            DocumentBuilder::deliveryChallan($order, $items, $tenant, $retailer, $address),
            str_replace('/', '-', $order['order_number']) . '-challan.pdf',
            $request->query('download') === '1'
        );
    }

    /**
     * GET /orders/{id}/credit-notes/{creditNoteId}/document.pdf
     *
     * Vehicle Planning Phase 7G3A. SUPER_ADMIN only — matching the
     * existing credit-note eligibility/issue routes, deliberately NOT the
     * broader ['*'] the other three documents above use (see routes.php).
     * Read-only and idempotent: no DocumentNumber consumption, no
     * credit_notes/credit_note_items mutation, no issuance logic — every
     * business rule here already ran once, at issue() time, in
     * CreditNoteService, which this method never calls into.
     */
    public function creditNote(Request $request, array $params): never
    {
        Auth::requireRole('SUPER_ADMIN');

        [$creditNote, $items, $tenant, $retailer, $address] = $this->loadCreditNote($params['id'], $params['creditNoteId']);

        // Document history (2026-09-22) — same rule as invoice() above.
        $snapshot = DocumentSellerSnapshot::find(Auth::tenantId(), 'CREDIT_NOTE', $creditNote['id']);
        $tenant = $snapshot ?? $tenant;

        Audit::record('printed', 'credit_note', $creditNote['id'], 'Printed credit note ' . $creditNote['credit_note_number']);

        $this->stream(
            DocumentBuilder::creditNote($creditNote, $items, $tenant, $retailer, $address, self::legacyNote($snapshot)),
            str_replace('/', '-', (string) $creditNote['credit_note_number']) . '.pdf',
            $request->query('download') === '1'
        );
    }

    /**
     * Document history (2026-09-22) — the one place this "was this reconstructed, not original" disclosure
     * is worded, so the invoice and credit-note reprints never say it two different ways. Null for every
     * document with no snapshot at all (pre-feature reprint, live tenant data, no claim being made either
     * way) and for every snapshot captured `AT_ISSUE` (a real issuance-time record — nothing to disclose).
     * Only a `LEGACY_BASELINE_CAPTURED` row — the one-time backfill's own honest admission that it captured
     * whatever the tenant record held on the day it ran, not what the document actually shipped with (see
     * scripts/backfill_document_seller_snapshots.php) — produces a note.
     */
    private static function legacyNote(?array $snapshot): ?string
    {
        if ($snapshot === null || $snapshot['source'] !== 'LEGACY_BASELINE_CAPTURED') {
            return null;
        }

        return 'Seller details above were preserved on ' . date('d M Y', strtotime((string) $snapshot['captured_at']))
            . '; the original issuance-time values were not recorded.';
    }

    // -----------------------------------------------------------------

    /** Scoped exactly like /orders — a document URL must not confirm that
     *  someone else's order exists. */
    private function load(string $orderId): array
    {
        [$scope, $scopeParams] = Auth::orderScope('o');

        // executive_name is the Sales Executive responsible for the order
        // (orders.sales_executive_id — set at order creation to the acting
        // executive, or the retailer's assigned executive otherwise; see
        // OrderService::create()), never placed_by_user_id, which is
        // whoever actually clicked submit and may be an Admin or the
        // retailer portal. Same join OrderController::index() already uses
        // for the same purpose.
        $order = Database::selectOne(
            'SELECT o.*, u.name AS executive_name
               FROM orders o
               LEFT JOIN sales_executives se ON se.id = o.sales_executive_id
               LEFT JOIN users u ON u.id = se.user_id
              WHERE o.id = :id AND o.tenant_id = :t AND o.deleted_at IS NULL ' . $scope,
            ['id' => $orderId, 't' => Auth::tenantId()] + $scopeParams
        );

        if ($order === null) {
            throw HttpException::notFound('Order');
        }

        return [
            $order,
            Database::select('SELECT * FROM order_items WHERE order_id = :id ORDER BY created_at ASC', ['id' => $orderId]),
            Database::selectOne('SELECT * FROM tenants WHERE id = :id', ['id' => Auth::tenantId()]) ?? [],
            Database::selectOne('SELECT * FROM retailers WHERE id = :id', ['id' => $order['retailer_id']]) ?? [],
            $order['delivery_address_id']
                ? Database::selectOne('SELECT * FROM retailer_addresses WHERE id = :id', ['id' => $order['delivery_address_id']])
                : null,
        ];
    }

    /**
     * Vehicle Planning Phase 7G3A — scoped exactly like load() above: a
     * document URL must not confirm that someone else's order or credit
     * note exists. One unified NULL check collapses "missing", "wrong
     * tenant", "wrong order", and "not ISSUED" into the same 404 — no
     * response shape or timing difference ever reveals which condition
     * failed. SUPER_ADMIN-only (enforced by the caller before this runs),
     * so no Auth::orderScope() role-scoping is needed here the way load()
     * above needs it for its broader ['*'] callers.
     *
     * Fixed, non-looped reads only — no query inside the item loop.
     */
    private function loadCreditNote(string $orderId, string $creditNoteId): array
    {
        $tenantId = Auth::tenantId();

        $creditNote = Database::selectOne(
            "SELECT cn.*, u.name AS created_by_name, i.invoice_number, o.order_number, o.delivery_address_id
               FROM credit_notes cn
               JOIN orders o ON o.id = cn.order_id AND o.tenant_id = cn.tenant_id AND o.deleted_at IS NULL
               LEFT JOIN users u ON u.id = cn.created_by_user_id
               LEFT JOIN invoices i ON i.id = cn.invoice_id
              WHERE cn.id = :noteId AND cn.tenant_id = :t AND cn.order_id = :orderId AND cn.status = 'ISSUED'",
            ['noteId' => $creditNoteId, 't' => $tenantId, 'orderId' => $orderId]
        );

        if ($creditNote === null) {
            throw HttpException::notFound('Credit note');
        }

        // credit_note_items JOINed straight to order_items for the frozen
        // product_name/sku/unit_code display fields — never the live
        // products table (Phase 7G3 decision lock, item 12/40: current
        // product master data must never drift what an issued credit
        // note's line items display).
        $items = Database::select(
            'SELECT ci.id, ci.order_item_id, ci.delivery_event_item_id, ci.quantity, ci.rate,
                    ci.discount_amount, ci.tax_rate, ci.cess_rate, ci.taxable_amount,
                    ci.cgst_amount, ci.sgst_amount, ci.igst_amount, ci.cess_amount, ci.line_total,
                    oi.product_name, oi.sku, oi.unit_code
               FROM credit_note_items ci
               JOIN order_items oi ON oi.id = ci.order_item_id
              WHERE ci.credit_note_id = :c
              ORDER BY ci.created_at ASC, ci.id ASC',
            ['c' => $creditNoteId]
        );

        return [
            $creditNote,
            $items,
            Database::selectOne('SELECT * FROM tenants WHERE id = :id', ['id' => $tenantId]) ?? [],
            Database::selectOne('SELECT * FROM retailers WHERE id = :id', ['id' => $creditNote['retailer_id']]) ?? [],
            $creditNote['delivery_address_id']
                ? Database::selectOne('SELECT * FROM retailer_addresses WHERE id = :id', ['id' => $creditNote['delivery_address_id']])
                : null,
        ];
    }

    private function stream(string $pdf, string $filename, bool $download): never
    {
        header('Content-Type: application/pdf');
        header(sprintf('Content-Disposition: %s; filename="%s"', $download ? 'attachment' : 'inline', $filename));
        header('Content-Length: ' . strlen($pdf));
        // Regenerated per request and may contain corrected details.
        header('Cache-Control: private, no-store');

        echo $pdf;
        exit;
    }
}
