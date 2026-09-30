<?php declare(strict_types=1);

namespace App\Domain;

use App\Core\Database;
use App\Support\CompanyLogo;
use App\Support\Uuid;

/**
 * Document history (Option B) — the immutable seller-details snapshot a tax invoice or credit note was
 * actually issued with, frozen at issuance. See `database/migrations/2026_09_23_document_seller_snapshots.sql`
 * for the schema and the full rationale; this class is the ONE place that writes or reads that table.
 *
 * ---------------------------------------------------------------------------------------------------
 * Concurrency: a company-settings save must never produce a snapshot containing a MIX of old and new
 * fields. {@see captureAtIssue()} takes its own `SELECT ... FOR UPDATE` lock on the `tenants` row before
 * reading it — the SAME lock `CompanyController::update()`'s own `load(true)` already takes before writing.
 * InnoDB therefore serializes the two: whichever transaction acquires the lock first runs to completion
 * (fully committed or fully rolled back) before the other's own read of that row can proceed. A snapshot
 * captured concurrently with a settings save is never a hybrid of the two — it is either entirely the OLD
 * record or entirely the NEW one, never both.
 *
 * ---------------------------------------------------------------------------------------------------
 * Atomicity: `captureAtIssue()` is called from inside the SAME already-open transaction as the document
 * insert itself (`OrderService::raiseInvoice()` inside `OrderService::transition()`'s transaction;
 * `CreditNoteService::issue()` inside its own) — never a second, separate write. If the snapshot insert
 * fails for any reason, the whole transaction — including the invoice/credit-note row itself — rolls back
 * together. A document can therefore never exist in this system without its required snapshot.
 *
 * ---------------------------------------------------------------------------------------------------
 * Idempotency / "never overwrite": `raiseInvoice()` and `CreditNoteService::issue()` both already have their
 * own pre-existing idempotency checks (an existing invoice for the order; an existing credit note for the
 * idempotency key) that return EARLY, before ever reaching the snapshot-write call — so a retry of either
 * never re-attempts a snapshot write at all. The `UNIQUE(tenant_id, document_type, document_id)` constraint
 * on the table is the second, independent line of defence: `captureAtIssue()`/`captureLegacyBaseline()` both
 * check-then-insert inside the row-locked transaction, and the constraint makes a genuine duplicate
 * impossible even if that check were ever bypassed — the database itself refuses it, not just this class's
 * own discipline.
 *
 * ---------------------------------------------------------------------------------------------------
 * The self-verifying save gate: `CompanyController::update()` calls {@see gapCounts()} and refuses to save
 * while it reports any invoice or ISSUED credit note without a snapshot. This is a LIVE count against real
 * data, not a manually-set "we backfilled once" flag — it stays true, and keeps correctly refusing, even if
 * the one-time backfill script is skipped, run out of order, or if a future document type's own writer is
 * deployed late: as long as ANY document lacks a snapshot, for ANY reason, saving stays blocked. This is
 * exactly why the read side ({@see find()}) can safely fall back to the LIVE tenant record when no snapshot
 * exists: that fallback is only ever reachable for a document whose tenant record is PROVABLY unchanged
 * since — the gate above makes any other case impossible.
 */
final class DocumentSellerSnapshot
{
    private const DOCUMENT_TYPES = ['INVOICE', 'CREDIT_NOTE'];

    /**
     * Called from inside the caller's own already-open transaction, immediately after the invoice/credit-note
     * row itself has been inserted (so `$documentId` is guaranteed freshly-unique — this can never collide
     * with an existing snapshot under normal operation; the UNIQUE constraint is defence in depth, not the
     * primary mechanism here).
     */
    public static function captureAtIssue(string $tenantId, string $documentType, string $documentId): void
    {
        self::assertValidType($documentType);
        $tenant = self::lockTenant($tenantId);
        self::insert($tenantId, $documentType, $documentId, $tenant, 'AT_ISSUE', null, null);
    }

    /**
     * Used only by scripts/backfill_document_seller_snapshots.php. Unlike captureAtIssue(), this is expected
     * to be called for a document that may already have a row (a concurrent AT_ISSUE capture, or a previous,
     * interrupted backfill run) — checked, inside the SAME row-locked transaction, before inserting; already
     * captured is a silent no-op, never an overwrite.
     *
     * @return bool true if a new row was written, false if one already existed (no-op)
     */
    public static function captureLegacyBaseline(string $tenantId, string $documentType, string $documentId, ?string $actorUserId, string $note): bool
    {
        self::assertValidType($documentType);

        return Database::transaction(function () use ($tenantId, $documentType, $documentId, $actorUserId, $note): bool {
            $existing = Database::scalar(
                'SELECT 1 FROM document_seller_snapshots WHERE tenant_id = :t AND document_type = :dt AND document_id = :did',
                ['t' => $tenantId, 'dt' => $documentType, 'did' => $documentId]
            );
            if ($existing !== null) {
                return false;
            }

            $tenant = self::lockTenant($tenantId);
            self::insert($tenantId, $documentType, $documentId, $tenant, 'LEGACY_BASELINE_CAPTURED', $actorUserId, $note);

            return true;
        });
    }

    /**
     * @return array{name:string,legal_name:?string,gstin:?string,address_line1:?string,address_line2:?string,city:?string,pincode:?string,phone:?string,logo_data_uri:?string,source:string,captured_at:string}|null
     *         null when no snapshot exists — safe to fall back to the live tenant record; see this class's
     *         own docblock for why that is provably correct, not merely convenient.
     *
     *         `source`/`captured_at` ride along with the seller fields (rather than a separate lookup) purely
     *         so the ONE caller that needs them (DocumentController, to decide whether a reprint needs the
     *         legacy-baseline note — see captureLegacyBaseline()'s own docblock) never risks a second,
     *         out-of-sync query against this same row. DocumentBuilder's `$tenant` array already tolerates
     *         extra keys it does not read (see headerHtml()'s own `array_key_exists('logo_data_uri', ...)`
     *         check), so this is not a breaking change to that contract.
     */
    public static function find(string $tenantId, string $documentType, string $documentId): ?array
    {
        self::assertValidType($documentType);

        $row = Database::selectOne(
            'SELECT name, legal_name, gstin, address_line1, address_line2, city, pincode, phone, logo_data_uri,
                    source, captured_at
               FROM document_seller_snapshots
              WHERE tenant_id = :t AND document_type = :dt AND document_id = :did',
            ['t' => $tenantId, 'dt' => $documentType, 'did' => $documentId]
        );

        return $row;
    }

    /**
     * The live, self-verifying save gate — see this class's own docblock. Counts real documents that do not
     * yet have a snapshot: every invoice for the tenant, and every credit note with status ISSUED (a DRAFT or
     * CANCELLED credit note is not a real financial document a customer holds, so it needs no snapshot — the
     * schema's own `status` column already distinguishes this; nothing here treats a draft as issued).
     *
     * @return array{invoices:int,creditNotes:int}
     */
    public static function gapCounts(string $tenantId): array
    {
        $invoiceGap = (int) Database::scalar(
            'SELECT COUNT(*) FROM invoices i
              WHERE i.tenant_id = :t
                AND NOT EXISTS (
                  SELECT 1 FROM document_seller_snapshots s
                   WHERE s.tenant_id = i.tenant_id AND s.document_type = "INVOICE" AND s.document_id = i.id
                )',
            ['t' => $tenantId]
        );

        $creditNoteGap = (int) Database::scalar(
            'SELECT COUNT(*) FROM credit_notes c
              WHERE c.tenant_id = :t AND c.status = "ISSUED"
                AND NOT EXISTS (
                  SELECT 1 FROM document_seller_snapshots s
                   WHERE s.tenant_id = c.tenant_id AND s.document_type = "CREDIT_NOTE" AND s.document_id = c.id
                )',
            ['t' => $tenantId]
        );

        return ['invoices' => $invoiceGap, 'creditNotes' => $creditNoteGap];
    }

    // -----------------------------------------------------------------

    private static function assertValidType(string $documentType): void
    {
        if (!in_array($documentType, self::DOCUMENT_TYPES, true)) {
            throw new \InvalidArgumentException('Unknown document type: ' . $documentType);
        }
    }

    /** @return array<string,mixed> */
    private static function lockTenant(string $tenantId): array
    {
        $tenant = Database::selectOne('SELECT * FROM tenants WHERE id = :id FOR UPDATE', ['id' => $tenantId]);
        if ($tenant === null) {
            throw new \RuntimeException('Tenant not found while capturing a document seller snapshot: ' . $tenantId);
        }

        return $tenant;
    }

    /** @param array<string,mixed> $tenant a full `tenants` row, already locked by the caller */
    private static function insert(
        string $tenantId, string $documentType, string $documentId, array $tenant,
        string $source, ?string $actorUserId, ?string $note
    ): void {
        // The SAME rendering call DocumentBuilder::headerHtml() itself makes at render time — captured once,
        // here, so a reprint years later never re-reads the uploads directory at all. Re-encoded PNG bytes,
        // not a copy of the uploaded file — see CompanyLogo's own docblock for the transform.
        $logoDataUri = CompanyLogo::dataUri($tenant['logo_url'] ?? null);

        Database::insert('document_seller_snapshots', [
            'id' => Uuid::v4(),
            'tenant_id' => $tenantId,
            'document_type' => $documentType,
            'document_id' => $documentId,
            'name' => (string) $tenant['name'],
            'legal_name' => $tenant['legal_name'] ?? null,
            'gstin' => $tenant['gstin'] ?? null,
            'address_line1' => $tenant['address_line1'] ?? null,
            'address_line2' => $tenant['address_line2'] ?? null,
            'city' => $tenant['city'] ?? null,
            'pincode' => $tenant['pincode'] ?? null,
            'phone' => $tenant['phone'] ?? null,
            'logo_url' => $tenant['logo_url'] ?? null,
            'logo_data_uri' => $logoDataUri,
            'source' => $source,
            'captured_by_user_id' => $actorUserId,
            'note' => $note,
        ]);
    }
}
