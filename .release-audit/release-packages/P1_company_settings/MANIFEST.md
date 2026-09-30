# P1 — Company settings (backend + frontend F1)

**Purpose.** Lets the SUPER_ADMIN set the seller identity printed on invoices, credit notes, purchase orders and challans (legal name, GSTIN, PAN, state, address, contact, logo) **and makes the PDFs print it**: the logo (re-encoded, downscaled, embedded from the existing upload store), a "Legal name:" line when it differs from the name, and address line 2. Tax calculations and every body figure are unchanged (a builder run with empty settings renders the same body as production's). Production's tenant record currently has **no GSTIN and no address** (verified read-only), and there was no screen to fix that.
**Also ships (frontend only, no behaviour change on the current backend):** the capability-aware reconciliation gates — required *before* P3, so it must be live first.

**Baseline to verify before ANY package** (production 2026-09-21): `src/` = 67 files unchanged since the assessed 7G3 baseline; `src/routes.php` sha256 `f3b5dbf85a6b1749a3883f4d731ec537c7a22453185a12feba0447579e5e8414`; live `public_html/index.html` = 7G4 `115955ce77b6b5828b6aa8525db4a63cf5f2216c7b951d8d960ccc6b0935afda`. If any differs, STOP and re-baseline (a package is only valid against the baseline it was built from).

**2026-09-23 note — partially superseded, read alongside `P9_document_history/MANIFEST.md`.** The
historical-document decision below (Option A) has since been settled as **Option B**, implemented in **P9**.
P9 ships current, final copies of `src/Domain/DocumentBuilder.php` and `src/Http/Controllers/CompanyController.php`
that **supersede this package's own copies** (deploy P9's after this package's, never instead of); P9's own
manifest documents the exact diff. The frontend build below is likewise superseded by P9's own newer full
build, which carries this package's own already-verified UI unchanged plus the document-history UI. Deploy
this package's files and frontend as documented here if P9 is not yet ready; if both are being deployed
together, deploy P9's frontend build (not this one) and P9's two superseding backend files after this
package's other files.

**2026-09-24 correction — "immediately" is a dependency/usage condition, not a scheduling-adjacency
requirement; two spots below previously read inconsistently (one said "after this package and P3", the
other dropped "and P3" and could be misread as "the very next package"). Both are corrected to the same
wording below.** P9's own manifest states its real dependency: P9 needs **P1 + P2 + P3** (P2 is already
applied to production). P9's `CompanyController::update()` gate (`DocumentSellerSnapshot::gapCounts()`)
reads the `document_seller_snapshots` table (P9's own M6 migration) and P9's own `DocumentSellerSnapshot`
class — neither exists until P9 itself is deployed, so P9 cannot be moved earlier than its own prerequisites
regardless of how "immediately" is read. **P7 has no dependency relationship with P1, P3 or P9** (it is
cron/operations tooling, independent of all of them — see `P7_operations/MANIFEST.md`), so it may sit
between P1 and P3 in the approved sequence (`P2 → P1 → P7 → P3 → P9 → ...`) with no conflict. "Immediately"
therefore means: once P1 and P3 are both live, deploy P9 without an arbitrary further delay — because the
gap between "P1's write route exists" and "P9's per-document gate exists" is a real, unprotected window (see
below), not a cosmetic one. It does **not** mean P9 must be the package deployed directly after P1.

**Company-settings write protection for the P1 → P7 → P3 → P9 window (2026-09-24).** Verified directly
against the code (not assumed): `CompanyController::update()` is the **only** write path to the `tenants`
table anywhere in this codebase — no other controller, script, or raw SQL statement updates it (checked via
a full-repo grep for `update('tenants'` and `UPDATE ... tenants`). P1's own packaged
`CompanyController.php` (sha256 `398cda1ce602…`) has **no gate at all** — it is P9's gate
(`DocumentSellerSnapshot::gapCounts()`) that supplies the protection, and that class/table do not exist
until P9 deploys. So if P1 is deployed and used as packaged, with P7/P3 (and any delay) in between it and
P9, a `PATCH /company` call from an authenticated SUPER_ADMIN — direct API call, not only the UI's Save
button — would write to `tenants` with **zero technical protection**, even though the owner has been asked
not to enter real data yet. The owner not clicking Save does not block this: **no existing verified control
in this codebase currently closes that gap** (the `Support/Capabilities.php` registry was checked and is
scoped only to advertising P3/P4/P5/P6 mutation routes to the frontend — it does not gate any write, and its
`KNOWN` list would need to be extended and a new enforcement point added to reuse it here, which is no
smaller than a purpose-built guard).
A minimal candidate fix was prepared and locally tested (8/8 passing, including: valid-looking input
still refused, a single trivial field still refused, an already-invalid payload refused with the guard's own
message rather than a validation error, the `tenants` row byte-identical after every attempt, no
`audit_logs` entry created by a refusal, role/auth checks unaffected) — see
`P1_company_settings/files/src/Http/Controllers/CompanyController.php` (sha256 `180c9d554f32…`, now this
package's actual deployed-payload copy — see the 2026-09-24 note directly below): an
unconditional refusal inserted as the first statement of `update()`, before validation or any DB access,
with the reasoning that in this specific window the refusal is not an approximation of P9's eventual
per-document count — it *is* what that count would evaluate to for every document, since no snapshot exists
for any of them yet.

**2026-09-24, later same day — included in this package's payload, explicitly authorized.** The reviewed
checksum (`180c9d554f328ed7872a18c15cc715cd2b3470e1e089eca411122351304e18cf`) was reverified before
inclusion and is now `files/src/Http/Controllers/CompanyController.php` and `SHA256SUMS`'s own entry for
that path, byte-for-byte identical to the tested candidate (diffed, not merely trusted). The **original
ungated P1 controller**, sha256 `398cda1ce602a8f86972c9605fedd9df3c2ca5132e1dbf01b75b7c58336491cc`, is
preserved here as audit history — not deleted or overwritten in the record — and its own diff against the
guarded version is `patches/Http__Controllers__CompanyController.php.write_guard.diff`.
**Confirmed the shared/canonical `apps/api-php/src/Http/Controllers/CompanyController.php` (P9's own,
already-integrated file, sha256 `425f61d6c51baba2710e546d2fb2deac70bcc78332bc6e32d8d7690589f1181b`) was
NOT touched** — this guard exists only inside this package's own `files/` copy, which is P1's deployment
payload, never the shared local source tree.
**Confirmed the guard remains effective through P7 and P3**: grepped both packages' own `files/` for any
reference to `CompanyController` or a `tenants` write — neither package touches either, so no other path
opens during that window. P9 is unaffected and continues to supersede this file entirely on its own deploy,
per its own manifest — nothing here changes P9's own gate or its own file.
**This is still local-only** — inclusion in the package's payload is not itself production authorization;
it is ready for its own production go/no-go alongside the rest of P1's payload, per the standing instruction
that stops before any production deployment under this task.

## Dependencies
None. Must be live BEFORE P3 (frontend gates). Independent of P2.

## Inventory
**Backend** (server paths relative to `/home/u339720665/domains/sadms.shop/`)

| File | sha256 | Action |
|---|---|---|
| `src/Http/Controllers/CompanyController.php` | `398cda1ce602…` | NEW controller |
| `src/Support/CompanyLogo.php` | `98f3e8d28a6d…` | NEW helper: validates the upload path, realpath-contained under uploads/, <=5 MB, re-encodes to PNG, <=480x160, returns a data URI or null |
| `src/Domain/DocumentBuilder.php` | `27c89a49bc21…` | REPLACES production file: header only (logo cell, legal-name line, address line 2); see patches/ |
| `src/routes.php` | `773de564549c…` | TARGETED PATCH of routes.php (see patches/routes.php.diff): +use CompanyController (import order), +2 SUPER_ADMIN routes GET/PATCH /company |

**Frontend F1** — full-build asset upload per the SADMS frontend procedure: `frontend/DIST_MANIFEST.sha256` (136 files), `frontend/UPLOAD_LIST_new_assets.txt` (**111 new assets**; the rest already on origin, byte-identical). New `index.html` sha256 `3d6f1bc4ae6a5a036aa4ce4da5469e9c9d7f93424223a169909c7a7132783174`, main JS `index-CsJzjqx2.js`, CSS `index-DJsR7tLo.css` (rebuilt again 2026-09-22 — this build additionally carries P8's two page changes, `NewOrderPage.tsx`/`RetailerDashboard.tsx`; see P8's own manifest for why that is safe to deploy ahead of P8's backend). Built with `VITE_API_URL=https://sadms.shop/api/v1 npm run build`. Contains: Company Settings page + sidebar link, capability-aware Delivery Reconciliation gates, the retailer-exposure credit UI (dormant until P3+P8's backend is live), and everything already live (7G4). Verified locally 2026-09-22: 825/825 vitest (67 files, +10 new across `NewOrderPage.creditCheck.test.tsx` (4) and `RetailerDashboard.creditHint.test.tsx` (6, revised same day to remove a client-side fallback and cover the whole credit card, not only its hint)), tsc clean, production-target build OK; `browser_checks_phase8.js` 12/12 and the 7G4 driver/plan-create matrix 192/192, both **re-run against this exact, final index (`3d6f1bc4ae6a5a036aa4ce4da5469e9c9d7f93424223a169909c7a7132783174`)** via `vite preview`.

**2026-09-24 correction — this exact build no longer exists anywhere reachable and cannot be deployed as
described above.** Investigated directly (not assumed): the physical `dist/` files this hash manifest
describes are gone — local source has moved past this snapshot (now integrates P9+P10 too), `apps/web` has
no git history to reconstruct the 2026-09-22 state from, and no preserved copy was found anywhere searched.
Full inventory: `.release-audit/FRONTEND_ARTIFACT_INVENTORY_2026-09-24.md`. **This package's backend payload
(4 files, including the write guard above) remains fully real, verified, and deployable — only this
Frontend F1 section is stale.** The frontend plan is revised: keep the currently-live 7G4 frontend in
service through P1's own deployment (and P7/P3/P9/P8 — proven compatible, see
`.release-audit/FRONTEND_CUTOVER_ASSESSMENT_2026-09-24.md`), and perform ONE combined cutover later using
`.release-audit/release-packages/FRONTEND_FINAL_combined_candidate_2026-09-24/` (a real, freshly built,
tested candidate containing every package's UI, including this one's) — see that candidate's own manifest
for the recommended timing and its supporting evidence. Do not attempt to deploy `frontend/
DIST_MANIFEST.sha256` as if real files back it; they do not.

No DB change. No migration.

Backend deployment rules (SADMS standard): fresh production pull + hash/diff of every file to be replaced; **full backup of the files first** (`cp -a` to a timestamped directory outside `public_html`) and a fresh DB dump if the package touches the DB; upload to a staging name, `php -l` on the server (PHP 8.2.33), verify sha256 against `SHA256SUMS`, then move into place; no rsync `--delete`; never replace `routes.php` wholesale from the working tree — use ONLY the package's `src/routes.php` (built from the production baseline; proven equal to the tested local routes when all packages are applied).

## Steps
1. Verify baseline. 2. Back up `src/routes.php` and current `public_html/index.html` (`index.html.bak_before_p1_<ts>`). 3. Deploy backend files (controller + routes). 4. Read-only check: unauthenticated `GET /api/v1/company` → **401** (route exists; was 404), other routes unchanged, `php -l` clean. 5. Frontend: upload the 111 assets FIRST, hash-verify, build the runtime graph, CDN warm-up ×2 (200 + MIME + sha), switch `index.html` LAST (mode 644), keep old assets. 6. Owner manual QA (below).

## Verification — kept separate
* **Local (done):** PHP `test_company_settings` 20/20 incl. negative control; `test_company_logo` **12/12 on PHP 8.2 + a real mPDF install** (2026-09-22 — the mPDF-dependent check, previously skipped for lack of the library, now actually runs and asserts a PDF with a logo embeds an image object while one without embeds none, not merely that no exception was thrown); 14 real PDFs (invoice, credit note, purchase order, challan; full details, empty settings, legal==name, missing/hostile logo path) rendered through the real `DocumentBuilder`/`OrderService`/`CreditNoteService` and inspected, both as PDF and rasterized to PNG for direct visual confirmation (`samples/`) — this is the actual answer to "is the logo really printed", not a description of the code: the invoice and credit-note PNGs visibly show the logo image, the "Legal name:" line, and the full address block in the header; the empty-settings PNG shows none of them and is otherwise identical, confirming the additive-only claim by eye, not just by diff.
* Method note, for the record: mPDF was not installed in this repo or the rehearsal image; the render was made possible by staging `mpdf/mpdf` (a prior session's local Composer install, reused) plus the two Hind TrueType files the renderer requires, fetched fresh from Google Fonts' mirror of the Indian Type Foundry's (freely licensed, OFL) Hind typeface — used only to make LOCAL rendering possible; nothing was installed on production and no font/library choice was changed.
* **Production, read-only (at deploy):** route exists (401), asset graph 200/MIME/sha, index sha.
* **Authenticated production QA (OWNER):** sign in as SUPER_ADMIN → Company Settings; enter the **real** legal name, GSTIN, PAN, address, pincode; Save; confirm the banner clears; open an existing invoice PDF and a credit-note PDF preview and check the seller block. **Do not enter placeholder data.**

## Owner inputs / decisions
* The real company details (nothing is invented or pre-filled by the system). **Production settings are unchanged and stay unchanged until the owner decides.**
* **Historical-document handling — DECIDED and IMPLEMENTED in P9 (2026-09-22), superseding the paragraph
  below.** The decision is Option B (preserve at issuance, B1-style legacy preservation for older documents)
  — see `P9_document_history/MANIFEST.md` for the full implementation, and deploy P9 immediately after this
  package and P3 (its own gate refuses the first company-settings save until P9's one-time backfill has run,
  so the risk this paragraph originally described — a reprint showing details the customer's copy never had
  — cannot actually occur once P9 is live). Original text, kept for the record: *"documents are rendered
  live from the company record; invoices/credit notes store no seller snapshot; production's record has
  never been edited, so every invoice printed so far showed the company name only (no GSTIN/address/logo).
  After saving, a reprint of an old invoice shows details that were not on the copy the customer received.
  Option A (reprint with current details) is what this package implements. Option B ... needs a new table
  and, for invoices, a change to protected OrderService::raiseInvoice() — not included, needs explicit
  approval..."*
* Per-setting effect on already-issued documents (name/legal name/GSTIN/address/phone/logo appear on reprint; PAN/email not printed; state code only affects NEW orders; stored tax figures never recomputed): table in `HISTORICAL_DOCUMENT_OPTIONS.md`.
* Logo: JPEG/PNG/WebP/GIF/BMP print; HEIC/AVIF/TIFF are stored but not printed (the settings page says so).
* Leave the state code (27) unless it is genuinely wrong: changing it changes CGST+SGST vs IGST on NEW orders (the screen makes you confirm).

## Prerequisites still open before P1 can go live (deployment itself needs owner approval — not requested)
1. Owner approval to deploy (backend 4 files + frontend full-build upload per the SADMS procedure).
2. ~~Owner decision A/B on historical documents~~ — **decided (Option B) and implemented in P9; deploy P9
   as soon as its own prerequisites (this package AND P3) are both live — see the 2026-09-24 correction
   above for why this is not "the very next package after P1" and how writes stay blocked in the interim —
   and in any case before entering any real company details (item 3).**
3. Real company details from the owner (legal name, GSTIN, PAN, address, pincode, logo file) — entered by the owner in the screen, not by us, and **only after P9 is also live and its backfill has run** (see P9's own manifest).
4. Re-run the Chromium checks against the rebuilt frontend (see above) and the read-only pre-deploy verification (baseline hashes, `php -l` on PHP 8.2.33 on the server).
5. Post-deploy: owner prints one invoice and one credit-note PDF and checks the seller block and logo; no test data may be entered into production.

## Rollback — three questions (evidence: `RECOVERY_MATRIX.md`)

**If P9 is NOT yet deployed**, the three answers below hold as originally written.

**If P9 IS also deployed**, do not follow the "Restore compatible code" step below — restoring this
package's own baseline `DocumentBuilder.php` would remove the `logo_data_uri`/snapshot-first logic P9 added
on top of it, which would make invoices/credit notes fall back to live-tenant rendering again. See
P9's own manifest's Rollback section instead; P9's answer supersedes this one once P9 is live.

* **Disable future access:** delete `CompanyController.php`, restore `routes.php` → `/company` 404; restore `index.html.bak_before_p1_<ts>` (old assets stay).
* **Restore compatible code:** restore the backed-up `DocumentBuilder.php`, delete `CompanyLogo.php`. The logo and the legal-name line stop printing; name/GSTIN/address still print (the baseline builder prints them too).
* **Data already written:** saved company values stay in `tenants`, and **reverting the code does not change what a reprint shows** (the baseline builder also reads the record live). Reverting a value is a manual scoped update using `audit_logs` (`entity_type='company'`, from/to). PDFs already sent to customers cannot be recalled. Risk: low for the code; the data effect on reprints is real and is the reason for the owner decision above.
