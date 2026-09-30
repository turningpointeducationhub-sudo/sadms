# P9 — Document history (Option B, B1-style legacy preservation)

**Purpose.** Freezes exactly the seller fields (`DocumentBuilder::headerHtml()`/`signatureHtml()`) a tax
invoice or credit note actually shows, at the moment it is issued, in a new `document_seller_snapshots`
table — so a later company-settings change (name, GSTIN, address, logo) can never retroactively alter
what an already-issued document shows on reprint. Owner decision 2026-09-22, `HISTORICAL_DOCUMENT_OPTIONS.md`:
**Option B for future documents, B1-style preservation for existing ones.** For an existing document, the
preserved record is a **capture-time baseline** (`source = 'LEGACY_BASELINE_CAPTURED'`), never a claim about
what the document was actually issued with — see the backfill script's own docblock and the note it writes
on every such row.

**Baseline to verify before ANY package**: same as every other package — see `README.md`. This package
additionally assumes **P1 and P3 are already live** (see Dependencies).

## Dependencies — P9 is NOT independently deployable

* **P2** (schema foundation) must already be applied — `document_seller_snapshots` has a real `FOREIGN KEY
  (tenant_id) REFERENCES tenants (id)`, same as every other package here.
* **P1** must already be live. P9 ships **current, final** copies of two files P1 already ships
  (`src/Domain/DocumentBuilder.php`, `src/Http/Controllers/CompanyController.php`) — these **supersede**
  P1's own copies; deploying P9's copies before P1 is live would overwrite files that do not yet exist on
  the server. `patches/*.diff_from_P1` show exactly what P9 adds on top of P1's already-packaged version.
* **P3** must already be live, for the same reason: P9 ships a current, final copy of
  `src/Domain/OrderService.php` (a **protected file** — see `patches/Domain__OrderService.php.diff_from_P3`),
  which supersedes P3's own copy.
* This mirrors P8's own documented relationship to P2/P3 (`P8_retailer_exposure/MANIFEST.md`) — the
  package that touches a file second ships that file's current state and documents the diff against the
  package that touched it first, rather than duplicating that package's own unrelated work.
* **Two different categories of "existing file," not one** — corrected 2026-09-24, do not conflate them:
  1. `DocumentBuilder.php`, `CompanyController.php`, `OrderService.php` — each **superseded from a named
     package** (P1, P1, P3 respectively). Their pre-P9 reference point is that package's own packaged copy,
     confirmed live before P9 deploys.
  2. `CreditNoteService.php`, `DocumentController.php` — **pre-existing production files that predate this
     entire P1–P10 sequence**. Neither P1 nor P3 nor any other package here ships or packages them; there is
     no package copy to point to as their pre-P9 state. Their only valid pre-P9 reference point is the
     actual live file on the server, captured as a deployment-time backup immediately before P9 replaces it
     — never assumed from this package's own local development history.

**Recalculated deployment order** (see `README.md` for the full graph): **P2 → P1 → P3 → P9**, and only
then P4/P5/P6/P8 (each already depends on P2/P3). P9 cannot move earlier: the migration needs P2's schema
conventions in place, and the two files it supersedes need their FIRST layer (P1's, P3's) live first.

## Inventory

**Backend** (server paths relative to `/home/u339720665/domains/sadms.shop/`)

| File | sha256 | Action |
|---|---|---|
| `database/migrations/2026_09_23_document_seller_snapshots.sql` | `76fb3ba9f0fc…` | NEW migration (M6). Additive only — no column on `invoices`, `credit_notes`, or `tenants` changes; no existing row is touched. |
| `database/rollbacks/rollback_2026_09_23_document_seller_snapshots.sql` | `b216c67978…` | NEW guarded rollback — refuses (SIGNAL 45000) if any row exists, so it can never silently discard a real preserved snapshot. |
| `src/Domain/DocumentSellerSnapshot.php` | `58ba3603bc…` | NEW. The one class that writes or reads `document_seller_snapshots`. `captureAtIssue()`, `captureLegacyBaseline()`, `find()`, `gapCounts()` (the self-verifying cutover gate — see its own docblock for why it is a live count, not a one-time flag). |
| `src/Domain/CreditNoteService.php` | `e22183866e…` | **2026-09-24 correction: existing production file, modified — not new.** This file already exists live (a pre-existing credit-note-issuance feature, predating this entire P1–P10 sequence; confirmed 2026-09-24 by direct SSH inspection — live file 952 lines, diffs cleanly against this package's copy with no unexpected difference). One addition: `DocumentSellerSnapshot::captureAtIssue($tenantId, 'CREDIT_NOTE', $creditNoteId);` after the credit-note-items insert, inside `issue()`'s own already-open transaction. Everything else in this file is production-unchanged. **Deployment must back up the actual live file immediately before replacing it** (see Deployment, below) — never treated as a fresh file with nothing to preserve. |
| `src/Http/Controllers/DocumentController.php` | `a80d4a075f…` | **2026-09-24 correction: existing production file, modified — not new.** This file already exists live (pre-existing invoice/purchase-order/challan/credit-note document rendering, predating this entire P1–P10 sequence; confirmed 2026-09-24 by direct SSH inspection — live file 195 lines, already has a working `creditNote()` method, diffs cleanly against this package's copy with no unexpected difference). `invoice()`/`creditNote()`: resolve the frozen snapshot first, live tenant only as fallback when no snapshot exists at all (never for a document issued after this feature's cutover); `legacyNote()` produces the "preserved on `<date>`" disclosure passed to `DocumentBuilder` for a `LEGACY_BASELINE_CAPTURED` snapshot only. `purchaseOrder()`/`challan()` are deliberately untouched — those two document types always show live data, unchanged by this feature. **Deployment must back up the actual live file immediately before replacing it** (see Deployment, below) — never treated as a fresh file with nothing to preserve. |
| `src/Domain/DocumentBuilder.php` | `d753e90d84…` | **Supersedes P1's copy** — see `patches/Domain__DocumentBuilder.php.diff_from_P1`. `headerHtml()`'s logo resolution now prefers `$this->tenant['logo_data_uri']` when the key is present (a frozen snapshot) over re-deriving from `logo_url` (P1's original, still the fallback for PO/challan and any pre-snapshot document). `taxInvoice()`/`creditNote()` gain one new, optional, defaulted (`= null`) trailing parameter (`$legacyNote`), rendered as its own line in `footerHtml()` only when set. Numbering, dates, amounts, tax calculations, and every other rendering path are byte-for-byte unchanged — proven in `DOCUMENT_HISTORY_PDF_EVIDENCE/` (below), not merely asserted. |
| `src/Http/Controllers/CompanyController.php` | `425f61d6c5…` | **Supersedes P1's copy** — see `patches/Http__Controllers__CompanyController.php.diff_from_P1`. `update()` gains the cutover gate (refuses with 409 while `DocumentSellerSnapshot::gapCounts()` is non-zero for the caller's tenant). `present()` replaces the old, always-`true` `reprintsUseCurrentDetails` field with `historicalDocumentsProtected` (bool) and `pendingLegacySnapshots` (`{invoices, creditNotes}`) — the previous field's claim ("reprinting shows current settings") is no longer true and would be actively misleading to keep. |
| `scripts/backfill_document_seller_snapshots.php` | `3874c8a838…` | NEW, one-time (safely re-runnable) CLI script. Captures a `LEGACY_BASELINE_CAPTURED` snapshot for every existing invoice and every existing `ISSUED` credit note that does not yet have one. Every row it writes carries a `note` saying, in plain words, that this is a capture-time baseline, not verified issuance-time history; the capture timestamp is the real run time, never backdated. `--dry-run` reports without writing; `--actor=<userId>` records who ran it. Ends with the exact same live re-check `CompanyController::update()`'s own gate performs, so its own exit message is provably consistent with what a save attempt will do next. |

**Frontend** — full-build asset upload (136 files; `frontend/DIST_MANIFEST.sha256`). **Supersedes P1's
frontend build entirely** — Vite's content-hashed filenames change for nearly every chunk between builds
regardless of which source files actually changed (confirmed by diffing the two manifests: almost no
filename survives unchanged), so there is no meaningful "only these files are new" subset the way P1's own
`UPLOAD_LIST_new_assets.txt` had against the untouched production baseline. **Upload all 136 assets fresh**,
verify, then switch `index.html` last — the exact same procedure P1's manifest documents, just against this
newer build. New `index.html` sha256 `17da7a85a03948804bb5073ef30779ae89e1d8ad556534d4ec5774cf8abbfe23`, `CompanySettingsPage-D2ywp0eD.js`
sha256 `317d17eee4eb…`. Built with `npm run build` (`tsc -b && vite build`), same as P1's own build command.

**2026-09-24 correction — like P1's, this exact build's physical files no longer exist anywhere reachable.**
Local source has moved past this 2026-09-23 11:15 snapshot (now also integrates P10, per
`INTEGRATED_SOURCE_BASELINE.md`); no preserved copy was found. See
`.release-audit/FRONTEND_ARTIFACT_INVENTORY_2026-09-24.md` for the full check and
`.release-audit/release-packages/FRONTEND_FINAL_combined_candidate_2026-09-24/` for a real, freshly built,
verified replacement candidate that supersedes both this build and P1's the same way this section already
says P9's was meant to supersede P1's — just built fresh rather than reused from either's stale manifest.
Changed source: `src/pages/CompanySettingsPage.tsx` (info banner rewritten for Option B behaviour: an
already-issued document is frozen, saving only affects documents issued from now on; new banner shown when
`historicalDocumentsProtected` is `false`, with the pending invoice/credit-note counts, matching the backend
gate so an admin sees why a save will be refused *before* trying), `src/types/company.ts` (`reprintsUseCurrentDetails`
→ `historicalDocumentsProtected` + `pendingLegacySnapshots`).

No other page, component, or route changed. `NewOrderPage.tsx`, `RetailerDashboard.tsx`, and every other
P1/P8-carried change are present in this build unchanged from their own already-verified state.

## Deployment — every replaced backend file needs a live backup first (2026-09-24 correction)

P9 replaces five existing backend files, not zero — `DocumentSellerSnapshot.php` and the migration/rollback
are the only genuinely new server-side additions. Immediately before replacing any of the five, back up the
actual live file (a timestamped copy, matching this codebase's own established
`<file>.bak_before_<feature>_<ts>` convention) and record its sha256:

* `src/Domain/OrderService.php` — pre-P9 reference: P3's own packaged copy, **reconfirmed live before P9
  deploys** (do not assume it still matches P3's package without checking — a hotfix or later edit could
  have changed it since P3 deployed).
* `src/Domain/DocumentBuilder.php`, `src/Http/Controllers/CompanyController.php` — pre-P9 reference: P1's
  own packaged copy, same reconfirm-before-trusting rule.
* `src/Domain/CreditNoteService.php`, `src/Http/Controllers/DocumentController.php` — pre-P9 reference: **no
  package ships these** (see Dependencies, above). Their only valid backup source is the actual live file,
  captured fresh immediately before P9 replaces it.

`DocumentSellerSnapshot.php` is genuinely new (nothing to back up — it does not exist pre-P9); rollback for
it is deletion, not restoration.

## Verification

* **Local (both stacks):** `test_document_history.php` — 14/14, all newly written for this feature
  (snapshot-at-issue, retry/idempotency safety, atomic all-or-nothing writes, the real concurrency race
  between a company-settings save and a live dispatch via `proc_open` + two standalone worker processes,
  tenant isolation, `gapCounts()` correctness, DRAFT/CANCELLED credit notes excluded, and the backfill CLI
  script's own idempotency). Stable across 4 repeated fresh-database runs (local MySQL) and clean on the
  PHP 8.2.33 + MariaDB 11.8.9 rehearsal stack.
* **Full existing backend regression suite**, both stacks: **66/66 files, 0 failures** (1266 assertions
  local MySQL / 1265 the rehearsal stack — the rehearsal stack's `test_delivery6c.php` needed one retry: its
  own already-disclosed pre-existing event-ordering flake, unrelated to this feature and not claimed fixed
  here). This surfaced and fixed real gaps unrelated to the feature's own logic: several older test bootstrap
  files (old-style explicit `require` lists, no PSR-4 fallback) needed a `require` for the new
  `DocumentSellerSnapshot`/`CompanyLogo` classes now that `OrderService`/`CreditNoteService` depend on them;
  several fixture-cleanup table lists needed `document_seller_snapshots` added (its FK into `tenants` blocked
  their own reset otherwise); `sadms_company_test`'s narrow hand-picked schema needed extending to the full
  production baseline, since `CompanyController`'s own gate now genuinely depends on `invoices`/`credit_notes`
  existing.
* **Full existing frontend suite:** `tsc --noEmit` clean; **827/827 vitest** (67 files, including
  `CompanySettingsPage.test.tsx` rewritten for the new field shape and banner copy, with 3 new checks for
  the pending-backfill banner). **Dedicated production build** (`npm run build`) verified against
  `browser_checks_phase8.js` (12/12) and the 7G4 driver/plan-create matrix (192/192) — both re-run against
  this exact, final build (`vite preview`), matching every prior package's own convention.
* **Real PDF evidence**, real mPDF engine, real end-to-end path (`OrderService::transition()` →
  `raiseInvoice()` → `captureAtIssue()`; `CreditNoteService::issue()` → `captureAtIssue()`;
  `DocumentController` → `DocumentSellerSnapshot::find()` → `DocumentBuilder`, over real HTTP):
  `DOCUMENT_HISTORY_PDF_EVIDENCE/` (README inside). Invoice PDFs rendered before and after a full company-
  settings change (name/address/GSTIN/logo all different) are **byte-for-byte identical**; the credit-note
  pair differs only in the PDF's own `/CreationDate` metadata (renders a second apart) — `pdftotext` output
  is character-for-character identical. A separate `LEGACY_BASELINE_CAPTURED` document (deliberately missing
  GSTIN/address at capture time) renders with those fields honestly absent (never filled from current
  settings) and the "preserved on `<date>`" disclosure line in its footer. Method note: mPDF was not
  installed in this repo; local rendering was made possible by staging `mpdf/mpdf` (reusing a prior local
  Composer install) plus the two Hind TrueType files the renderer requires, fetched fresh from Google Fonts'
  mirror of the (OFL-licensed) Indian Type Foundry Hind family — used only to make LOCAL rendering possible;
  nothing was installed on production.
* **Pre-existing observation, not introduced by this change, not fixed here** (out of scope — "document-
  history behaviour only"): every rendered PDF's footer visibly duplicates once per page (confirmed present
  identically on a document with no legacy note, predating this feature). See
  `DOCUMENT_HISTORY_PDF_EVIDENCE/README.md`.

## The cutover — why it cannot leave a gap

`CompanyController::update()`'s gate (`DocumentSellerSnapshot::gapCounts()`) is a **live count against real
data**, not a one-time flag — it stays correct even if the backfill script is skipped, run out of order, or
this package's writer code is deployed later than expected. Rehearsed sequence:

1. Deploy P2 (if not already), then P1, then P3 (if not already) — this package's real dependency chain.
2. Apply the M6 migration (`document_seller_snapshots` table).
3. Deploy this package's backend files (the writers — `OrderService.php`, `CreditNoteService.php` — and the
   gate — `CompanyController.php` — go live together, in the same deploy).
4. Run `scripts/backfill_document_seller_snapshots.php` once (real, `--actor=<owner's user id>`). Every
   document issued from step 3 onward already has its own `AT_ISSUE` snapshot by the time this runs (or, in
   the reverse race, the backfill's own transaction commits first and the `AT_ISSUE` writer never runs for
   that same document — `captureAtIssue()` only ever fires once, immediately after a brand-new document row
   is inserted, so the two writers can never target the same `document_id`; either order is safe — see
   `DocumentSellerSnapshot`'s own concurrency docblock).
5. Deploy the frontend build.
6. The gate is now live and self-verifying: a company-settings save attempted at ANY point after step 3 is
   refused until the count is genuinely zero. There is no window in this sequence where a save could
   succeed while a real document still lacks its snapshot.

**Concurrent settings-change-during-backfill** is the same guarantee, already proven in
`test_document_history.php` check 5 via real, separate OS processes: `FOR UPDATE` on the `tenants` row
(taken by both `captureAtIssue()`/`captureLegacyBaseline()` and `CompanyController::update()`'s own
`load(true)`) serializes the two — a snapshot is never a hybrid of old and new fields.

## Owner inputs still needed

* **Genuine company information for production setup** — real legal name, GSTIN, PAN, address, pincode,
  logo file. Production's tenant record has no GSTIN or address today (per P1's own manifest); this package
  changes nothing about that fact, only how a save now behaves once entered. No placeholder data was ever
  entered anywhere in this package's own testing (synthetic, obviously-fake values throughout —
  `DOCUMENT_HISTORY_PDF_EVIDENCE/`).
* **Confirmation to run the one-time backfill** on production, with a real `--actor=` (an owner/admin user
  id) — the last step before company settings can be saved for the first time.
* Explicit approval to deploy P1/P3 first if either is not yet live in production (both remain undeployed
  as of this writing — see `README.md`'s status summary).

## Rollback

**2026-09-24 correction.** An earlier version of this section restored `CreditNoteService.php` and
`DocumentController.php` by pointing at "P1's/P3's own already-packaged copies" — wrong, since neither
package ships either file (see Dependencies, above); there is no such copy to restore from. This version
restores every replaced file from its own **deployment-time backup** (see Deployment, above), never from
another package's stored copy assumed to match.

* **Before the migration is applied / before this package is deployed at all:** nothing changed yet;
  no action needed.
* **`src/Domain/DocumentSellerSnapshot.php`:** genuinely new — delete it. Nothing to restore.
* **`src/Domain/OrderService.php`, `src/Domain/DocumentBuilder.php`, `src/Http/Controllers/CompanyController.php`,
  `src/Domain/CreditNoteService.php`, `src/Http/Controllers/DocumentController.php` — restore each from ITS
  OWN deployment-time backup** (the live file captured immediately before P9 replaced it, per Deployment
  above), never deleted, never assumed equal to any package's stored copy. This applies identically whether
  the file's pre-P9 owner was a named package (P1, P3) or no package at all (`CreditNoteService.php`,
  `DocumentController.php`) — the backup, not the package registry, is the source of truth for what "pre-P9"
  actually was on this server.
* **After the migration but before any real snapshot rows exist:** the guarded rollback
  (`rollback_2026_09_23_document_seller_snapshots.sql`) refuses (SIGNAL 45000) if any row exists — so it is
  only usable in this exact window, by design, not as a general "undo" available later.
* **After real snapshot rows exist (the backfill has run, or any document has been issued under this
  feature):** the table and every `logo_data_uri` it holds must be **preserved**, not dropped — they are
  now the only record of what those documents actually showed. Restoring the pre-P9 backups of
  `OrderService.php`/`CreditNoteService.php`/`DocumentController.php`/`DocumentBuilder.php`/
  `CompanyController.php` at this point is **not a safe rollback**, whatever they are restored from: it
  would restore live-tenant-record rendering for invoices/credit notes, which — the moment anyone next saves
  company settings — **would** change what an already-issued document shows on reprint, exactly the outcome
  this whole package exists to prevent. The only safe rollback past this point is code-only: revert
  `CompanyController.php`'s gate (stop refusing saves) while leaving `DocumentController.php`'s
  snapshot-first read path in place, so existing snapshots keep protecting the documents they already cover,
  even if new ones stop being captured. Any further rollback needs an explicit, separately-reviewed decision
  — never a reflexive "restore the old file(s)."
* Referenced logo assets (`logo_data_uri`, embedded directly in each snapshot row — not a path into the
  uploads directory) require no separate backup; they travel with the table itself.
