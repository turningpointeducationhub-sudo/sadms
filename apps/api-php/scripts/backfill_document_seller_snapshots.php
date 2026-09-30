<?php declare(strict_types=1);

/**
 * ONE-TIME (but safely re-runnable) legacy-baseline backfill — Document history, Option B, B1-style.
 *
 * For every existing invoice, and every existing ISSUED credit note, that does not yet have a
 * `document_seller_snapshots` row, captures the CURRENT tenant record as that document's baseline —
 * `source = 'LEGACY_BASELINE_CAPTURED'`, never `'AT_ISSUE'`. This is NOT a claim that these were the details
 * the document was actually issued with; every row this script writes carries a `note` saying exactly that,
 * in plain words, and the capture timestamp is the REAL time this script ran — never backdated to the
 * document's own issue date.
 *
 * WHEN TO RUN THIS: after the migration (2026_09_23_document_seller_snapshots.sql), the snapshot-writer code
 * (OrderService::raiseInvoice(), CreditNoteService::issue()), the settings-save gate
 * (CompanyController::update()), and the snapshot-aware read path (DocumentController) are ALL already live —
 * and BEFORE the first real company-settings save. `CompanyController::update()`'s own gate
 * (DocumentSellerSnapshot::gapCounts()) already enforces "not before this script has covered every existing
 * document" mechanically — running this script (once) is what satisfies that gate, nothing else does.
 *
 * WHILE A REAL SETTINGS SAVE COULD STILL BE ATTEMPTED (and refused) DURING A BACKFILL RUN: no gap window.
 * Every write below is guarded by DocumentSellerSnapshot::captureLegacyBaseline()'s own check-then-insert,
 * inside a per-document transaction; a document that the AT_ISSUE writer captures WHILE this script is
 * mid-run (a real order being dispatched, or a real credit note being issued, concurrently) already has its
 * own row by the time this script's own SELECT reaches it (or, in the reverse race, this script's own
 * transaction commits first and the AT_ISSUE writer never runs for that same document_id at all, since
 * captureAtIssue() is only ever called once, right after a BRAND NEW document row is inserted — the two
 * writers can never target the same document_id). Either order is safe; this script never overwrites a row
 * that already exists, and never skips one that still needs it — re-running it after an interruption (or
 * after new documents have been issued since the last run) is the same one supported operation, not a
 * special "resume" mode.
 *
 * Run: php scripts/backfill_document_seller_snapshots.php [--actor=<userId>] [--dry-run]
 *   --actor=<userId>  Recorded as captured_by_user_id on every row this run writes (omit to leave it NULL).
 *   --dry-run         Reports what WOULD be captured, writes nothing.
 */

require __DIR__ . '/../src/autoload.php';
require_once __DIR__ . '/../src/Support/CompanyLogo.php';
require_once __DIR__ . '/../src/Domain/DocumentSellerSnapshot.php';

use App\Core\Config;
use App\Core\Database;
use App\Domain\DocumentSellerSnapshot;

// Testing: env vars are already set via putenv() before this script runs; loading a nonexistent path marks
// Config as "loaded" without reading a real file, so those putenv() values win. Any other run: unchanged —
// Config::get() lazily loads the project's own .env the first time it is asked for a value, exactly like
// every other entry point in this codebase.
if (getenv('APP_ENV') === 'testing') {
    Config::load('/nonexistent.env');
}

$actorUserId = null;
$dryRun = false;
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--actor=')) {
        $actorUserId = substr($arg, strlen('--actor='));
    }
    if ($arg === '--dry-run') {
        $dryRun = true;
    }
}

$note = 'Seller details were preserved on the capture date shown; their original issuance-time values were not '
    . 'recorded and are not represented here.';

$tenants = Database::select('SELECT id, name FROM tenants WHERE is_active = 1', []);
$totalCaptured = 0;
$totalSkipped = 0;

foreach ($tenants as $tenant) {
    $tenantId = (string) $tenant['id'];

    $invoiceRows = Database::select(
        "SELECT i.id FROM invoices i
          WHERE i.tenant_id = :t
            AND NOT EXISTS (SELECT 1 FROM document_seller_snapshots s
                              WHERE s.tenant_id = i.tenant_id AND s.document_type = 'INVOICE' AND s.document_id = i.id)
          ORDER BY i.created_at ASC",
        ['t' => $tenantId]
    );

    $creditNoteRows = Database::select(
        "SELECT c.id FROM credit_notes c
          WHERE c.tenant_id = :t AND c.status = 'ISSUED'
            AND NOT EXISTS (SELECT 1 FROM document_seller_snapshots s
                              WHERE s.tenant_id = c.tenant_id AND s.document_type = 'CREDIT_NOTE' AND s.document_id = c.id)
          ORDER BY c.created_at ASC",
        ['t' => $tenantId]
    );

    $pending = count($invoiceRows) + count($creditNoteRows);
    if ($pending === 0) {
        continue;
    }

    echo "Tenant {$tenant['name']} ($tenantId): " . count($invoiceRows) . " invoice(s), "
        . count($creditNoteRows) . " credit note(s) pending.\n";

    if ($dryRun) {
        $totalCaptured += $pending;
        continue;
    }

    foreach ($invoiceRows as $row) {
        $wrote = DocumentSellerSnapshot::captureLegacyBaseline($tenantId, 'INVOICE', (string) $row['id'], $actorUserId, $note);
        $wrote ? $totalCaptured++ : $totalSkipped++;
    }
    foreach ($creditNoteRows as $row) {
        $wrote = DocumentSellerSnapshot::captureLegacyBaseline($tenantId, 'CREDIT_NOTE', (string) $row['id'], $actorUserId, $note);
        $wrote ? $totalCaptured++ : $totalSkipped++;
    }
}

echo ($dryRun ? "[dry run] would capture: " : "captured: ") . $totalCaptured
    . ($dryRun ? "" : " (skipped, already existed: $totalSkipped)") . "\n";

// Final, live re-check — the exact same query the settings-save gate itself runs — so this script's own exit
// message is provably consistent with what CompanyController::update() will decide next, not a separate claim.
foreach ($tenants as $tenant) {
    $gaps = DocumentSellerSnapshot::gapCounts((string) $tenant['id']);
    $ready = $gaps['invoices'] === 0 && $gaps['creditNotes'] === 0;
    echo "  {$tenant['name']}: " . ($ready ? 'READY — company settings can now be saved.' : "NOT READY — {$gaps['invoices']} invoice(s), {$gaps['creditNotes']} credit note(s) still pending.") . "\n";
}
