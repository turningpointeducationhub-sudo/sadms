# P10 — Vehicle Plan Summary → Order Details → Client Report

> **⚠ 2026-09-25 — P10 is LIVE (2026-09-24). DO NOT redeploy this package's
> `files/…/VehiclePlanSummaryController.php` (`9d2c0cf2…`)**: it predates the main-export layout change
> (`c7729b92…`) and the export fixes (`86d40235…`, the current live/shared baseline — see
> `INTEGRATED_SOURCE_BASELINE.md` and `DEPLOYMENT_LOG.md`). Redeploying it would revert both. Everything below
> is kept unchanged as historical release evidence; its PRE-/POST-P10 recovery steps apply to that deployment only.

**Purpose.** Adds the Client Report (one row per order per plan — SR. NO., SALESMAN, INVOICE NO., SHOP NAME,
one column per distinct product/unit riding on the trip, BILL AMT., and blank CASH/ONLINE/BALANCE/TOTAL/REMARK
for handwritten entry at collection) alongside the existing Detailed Items view, on screen, in print, and as
its own Excel workbook. Source: isolated repo `~/Downloads/sfa-oms-wt-vps-client-report`, branch
`feature/vps-client-report`, commit `a23c3efdfa1873a470c0ff30facfa86392aaa01b`, against `baseline`
`fe591199607b0b9548693eaee8a1d19359bb4e05` (a snapshot of this same shared tree, already carrying P9's
document-history work). Verified independently (not merely trusted) before integration: 21 new backend
checks + the 51 existing report checks (20+17+14) re-run from the isolated copy against the shared local
database; 835 frontend tests, clean typecheck, in the isolated copy. Integrated into this shared tree
2026-09-23; re-verified here at **67 backend files / 1295 assertions / 0 failures** and **68 frontend files /
835 tests / 0 failures**, clean typecheck, clean production build.

**Baseline to verify before ANY package**: same as every other package — see `README.md`.

## Dependencies — P10 is NOT independently deployable, and must go LAST

* **P2** (schema foundation) and **P3** (backend convergence) must already be live — the report reads the
  per-trip snapshot rule through `VehiclePlanSnapshotReadService` and `vehicle_plan_order_items`, neither of
  which exists on production today (prod schema 2026-09-21 has no such table; P3's own manifest lists the
  service as "NEW file, not on production"). Same prerequisite the existing Detailed Items columns already
  have — confirmed against the current release register, not assumed.
* **Every package that ships a full `routes.php` or a full frontend `dist` build must be deployed BEFORE
  this one**: P1, P4, P5, P6 each ship a complete `routes.php` (a whole-file deploy of any of them after
  this report would silently drop the two new routes); P1 and P9 each ship a complete frontend `dist` build
  (an atomic whole-`dist` deploy from either, after this report, would silently drop this report's UI). P10
  therefore goes **after P6** (the last routes.php-replacing package) **and after P9** (the last
  frontend-replacing package) — i.e., dead last in the release order. This avoids re-touching any
  already-built package's own `routes.php`/`SHA256SUMS` at all; the alternative the source branch's own
  `integration/README.md` offered (patch every packaged `routes.php` that might deploy after this report)
  is unnecessary once the release order itself puts this package last.
* Supersedes **P3's own copy** of `src/Http/Controllers/VehiclePlanSummaryController.php`
  (`patches/Http__Controllers__VehiclePlanSummaryController.php.diff_from_P3` shows the exact diff — 578
  insertions, 1 deletion: the only change to code P3 already ships is one additive `oi.product_id` in the
  existing item query; everything else is new methods). Deploy this package's copy of that file strictly
  after P3's.
* Independent of P4/P5/P6/P8 — a different problem domain; reads no closure/return/re-plan/credit-exposure
  table or field, and is read by none of them.

**Recalculated deployment order** (supersedes the source branch's own "currently expected to be after P6"
guess, which did not know about P9): **P2 → P1 → P7 → P3 → P9 → P8 → P4 → P5 → P6 → P10.**

## Inventory

**Deployed runtime files vs. everything else, stated plainly**: only `files/` (covered by `SHA256SUMS`,
verified 2026-09-24 to match the current shared-tree source exactly) and `frontend/DIST_MANIFEST.sha256`
(verified 2026-09-24 to match the actual built `dist/` on disk exactly) are deployed to production.
`patches/` are reference diffs applied during deployment, not copied as literal files.
`test_vehicle_plan_summary_client_report.php` is **not** part of this package at all — it lives only in the
source tree (`apps/api-php/`) as a local regression check, exactly like every other `test_*.php` file in this
codebase, and is never deployed. `preview/` is explicitly non-deployed, synthetic visual evidence only (every
image and the PDF itself say so). This `MANIFEST.md` and every other document in `.release-audit/` are
planning/audit records, not deployable artifacts, and are not covered by any checksum or package inventory —
confirmed by direct search: no `SHA256SUMS` file anywhere in this directory references a `MANIFEST.md`,
`README.md`, `RECOVERY_MATRIX.md`, or `EVIDENCE.md`.

**Backend** (server paths relative to `/home/u339720665/domains/sadms.shop/`)

| File | sha256 | Action |
|---|---|---|
| `src/Http/Controllers/VehiclePlanSummaryController.php` | `9d2c0cf2a5…` | **Supersedes P3's copy** — see `patches/Http__Controllers__VehiclePlanSummaryController.php.diff_from_P3`. Adds `orderDetails()` and `clientReportExport()`, `buildOrderDetails()`, `buildClientReportWorkbook()`, `clientReport()`, `clientMembershipRows()`, `clientProductColumns()`, `clientInvoiceNumbers()`, `buildClientReport()`, `presentQuantities()`, `presentDetailItem()`, `buildClientReportSheets()` — all new, built entirely on the existing `resolveFilters()`/`planRows()`/`itemDetailRows()`/`withPlannedItemValues()`/`guardPlanCount()` helpers P3 already ships. One additive change to existing code: `itemDetailRows()`'s query now also selects `oi.product_id` (needed to key product columns), alongside the fields it already selected. |
| `src/routes.php` | n/a — **targeted patch only, see `patches/routes.additions.patch`** (3 added lines; never a full-file replace, since P1/P4/P5/P6 all touch this same file and this package must never be the one that discards their additions). Adds `GET /reports/vehicle-plan-summary/order-details` and `GET /reports/vehicle-plan-summary/client-report.xlsx`, both `['SUPER_ADMIN']`. Applied and verified clean (`patch --dry-run`) against this shared tree's own routes.php, itself confirmed unchanged from the source branch's own `baseline` snapshot immediately before integrating. |

No new backend class, no schema change of its own (relies entirely on P2's/P3's existing schema and service).

**Frontend** — full-build asset upload (136 files; `frontend/DIST_MANIFEST.sha256`). **Supersedes P9's
frontend build** (itself superseding P1's) — built from source containing BOTH P9's document-history UI
changes (`CompanySettingsPage.tsx`, `types/company.ts`) and this report's own two frontend files, so this is
the one build that must actually reach production once both features are live; do not deploy P1's or P9's
own frontend builds after this one. New `index.html` sha256
`961a6ab83b87318b193157a23da1d04644bf9771efca4fac3d2b94fde98989c1`,
`VehiclePlanSummaryPage-DtO6uLLg.js` sha256 `2d14b48f38ad…`. Built with `npm run build` (`tsc -b && vite build`).
Changed/added source:
* `src/pages/VehiclePlanSummaryPage.tsx` — added the Order Details query and rendered
  `<VehiclePlanOrderDetails>`; refactored the single `downloadExcel()`/`exporting: boolean` into a shared
  `downloadWorkbook(kind, file, filename)` used by both the existing summary export (byte-identical URL,
  filename and behaviour) and the new Client Report export.
* `src/components/vehiclePlans/VehiclePlanOrderDetails.tsx` (new) — Client Report / Detailed Items tabs, the
  sheet table shared verbatim between screen and print (so they can never drift), print pagination
  (`printSections()`, 9 products per section or 3 with the trailing BILL AMT./collection columns), Client
  Report Excel download button.

Every other page, component and route is unchanged from what P9 already carried.

## Verification

* **New backend suite**, `test_vehicle_plan_summary_client_report.php` — 21/21, independently re-run (not
  merely trusted from the source branch) against this shared tree's own local database: dynamic product
  columns from actual trip lines (never the catalog and never a fixed mapping), catalog display order with
  off-catalog fallback, mixed units kept as separate columns, multiple lines of one product summed once,
  split-order snapshot allocation (6+4=10, correctly marked on both trips, omitted line not resurrected),
  legacy (no-snapshot) memberships fall back to full order-item quantities, actual issued `INV/` numbers
  (never `SO/` substituted, several invoices for one order shown without multiplying rows), collection cells
  always `null` (no payment table read), no cross-trip grand total, company isolation (tenant B sees only its
  own plan/product/invoice), the existing two-sheet export unchanged, the new Client Report workbook (dynamic
  columns, horizontal pagination beyond `CLIENT_XLSX_FIT_PRODUCTS`), and the per-export plan-count cap.
* **Existing report suite**, re-run alongside it: `test_vehicle_plan_summary.php` 20/20,
  `test_vehicle_plan_summary_planned_trip.php` 17/17, `test_vehicle_plan_summary_xlsx_roundtrip.php` 14/14 —
  no regression.
* **Full existing backend regression suite**, integrated: **67 files / 1295 assertions / 0 failures** (local
  MySQL) — includes every check from every prior local package (P1–P9) plus this one, run together in the
  same tree for the first time.
* **Full frontend suite + typecheck + production build**, integrated: **68 files / 835 tests / 0 failures**;
  `tsc --noEmit` clean; `npm run build` clean.
* **Existing browser-check suites, re-run against this exact combined build** (`vite preview`):
  `browser_checks_phase8.js` 12/12 (includes the Company Settings section — confirms P9's UI and this
  report's UI coexist in one bundle with no interference), 7G4 driver/plan-create matrix 192/192.
* **Dedicated smoke check of the new feature itself** (neither existing script exercises it), real Chromium
  against this exact build: dynamic product-column headers render (including a Devanagari name), an actual
  issued `INV/` number renders, an order without an invoice shows `—`, the split-order `†` marker renders,
  BILL AMT. and the blank CASH/ONLINE/BALANCE/TOTAL/REMARK headers render, the Detailed Items tab shows
  item-level rows, zero page errors, zero console errors, no ErrorBoundary screen. 12/12.
* **Visual/print preview** (`preview/` in the source branch, all marked SYNTHETIC — made-up orders, products
  and invoices, disclosed on every image and in the PDF itself): on-screen table with sticky
  identifying columns, the same table scrolled to the BILL AMT./collection columns (all blank as required),
  a mobile viewport render, and a print/PDF render showing correct horizontal pagination
  ("Section 1 of 3: products 1–9 of 13") with a repeated SR. NO.–SHOP NAME block. **Note carried over
  from the source terminal, not resolved here:** the original screenshot this feature was specified against
  never reached the isolated terminal, so visual match to that photograph specifically has not been verified
  — only internal consistency (screen/print/Excel agree with each other and with the stated requirements).
* **Joins verified not to multiply rows or amounts**: `clientMembershipRows()` joins order → sales executive
  → user only (to-one throughout); invoices and item quantities are queried and grouped separately, never
  joined into the row query — proven by dedicated checks ("several invoices for one order... no
  multiplication", "multiple lines of one product... summed once; bill amount counted once").

## Deployment sequence

1. Confirm P2 and P3 are live (this package's hard prerequisite) and P1, P4, P5, P6, P8, P9 are live (so this
   package is the last one touching `routes.php` or the frontend `dist`, per Dependencies above).
2. Deploy `src/Http/Controllers/VehiclePlanSummaryController.php` (supersedes P3's copy).
3. Apply `patches/routes.additions.patch` to the live `routes.php` (`patch --dry-run` first as a precheck;
   it applies cleanly against this shared tree's own file, itself confirmed byte-identical to the source
   branch's own pre-integration baseline).
4. Read-only check: `GET /reports/vehicle-plan-summary/order-details` unauthenticated → 401 (route exists);
   `php -l` clean; existing `/reports/vehicle-plan-summary`/`/reports/vehicle-plan-summary/export.xlsx`
   unchanged.
5. Deploy the frontend build (`frontend/DIST_MANIFEST.sha256`, 136 files) — upload all fresh, verify, switch
   `index.html` last, same procedure as every prior package.
6. Owner manual QA (below).

## Owner QA

* Open Vehicle Plan Summary → a real vehicle plan's Order Details → Client Report: confirm product columns
  match the plan's real products/units, invoice numbers are the real issued `INV/` numbers, orders without an
  invoice show `—`, BILL AMT. and collection columns render, print/PDF paginates sensibly.
* Confirm a real split order (on two trips) shows the `†` marker and its own allocation on each trip, never a
  combined total.
* Confirm the existing Detailed Items tab and the original `export.xlsx` (two-sheet) download are unchanged.
* Confirm roles: SALES_EXECUTIVE/DRIVER/RETAILER cannot reach either new route (`['SUPER_ADMIN']`, same as
  the existing summary/export routes).

## Rollback

**2026-09-24 correction (second pass).** The first correction of this section added a deployment-time
backup but compared the CURRENT live state against only that one backup (PRE-P10). A single comparison
cannot distinguish "rollback already done" from "unexpected drift" — both look like "doesn't match the
backup." This version uses **two** reference manifests and a three-way classification before touching
anything. See `RECOVERY_MATRIX.md`'s own P10 section for the fuller procedural version; this is the summary.
No source change, no broad test rerun, no production access, and no deployment is authorized by this
correction — documentation only.

* **No database rollback is required for P10 itself** — it ships no migration and makes no schema change of
  its own (see Inventory: it relies entirely on P2's/P3's already-existing schema).

### Two manifests

1. **PRE-P10 manifest** — sha256 of the actual deployment-time backup: the live
   `VehiclePlanSummaryController.php`, the live cumulative `routes.php`, and the complete live frontend
   asset directory + `index.html`, captured immediately before deploying P10 (after P1–P9 are confirmed
   live). **Not yet taken — nothing here is deployed.** Taking it is the first step of the actual P10
   deployment, not a step performed now.
2. **EXPECTED POST-P10 manifest** — sha256 of what P10 is supposed to produce, computed from this package's
   own artifacts: the controller = this package's `files/…/VehiclePlanSummaryController.php` (already
   recorded in `SHA256SUMS`); `routes.php` = the PRE-P10 backup's own routes.php with
   `patches/routes.additions.patch` applied to a COPY of it (compute this hash right after taking the PRE-P10
   backup, before touching the live file, so it reflects the real cumulative routes.php this specific
   deployment will produce — never assumed in advance); frontend = this package's own
   `frontend/DIST_MANIFEST.sha256` (already recorded).

### Before restoring anything

1. **Verify backup integrity against PRE-P10** — re-hash the backup copies themselves and confirm they equal
   the PRE-P10 manifest recorded at capture time (catches a corrupted or incomplete backup before it is ever
   relied on).
2. **Check the complete affected file set as one unit** — hash the CURRENTLY deployed controller,
   `routes.php`, and full frontend asset set, all three, before deciding anything.
3. Compare that complete current-state set against both manifests and classify:
   * **Everything matches EXPECTED POST-P10** → normal state, P10 deployed and unchanged since. Proceed to
     restore.
   * **Everything matches PRE-P10** → rollback is already complete (or P10 never actually took effect).
     **Report this and stop — do not attempt to restore again.**
   * **Anything else** (some files match POST-P10, some match PRE-P10, or any file matches neither) → mixed
     or unexpected state. **Stop. Restore nothing. Report exactly which file(s) are unexpected and how they
     differ from both manifests**, for manual review — a blind restore here could discard a legitimate later
     change (a hotfix, or a package deployed after P10 that also touches one of these files).

### Restoring (only after "everything matches EXPECTED POST-P10")

Restore the verified PRE-P10 backup — controller, `routes.php`, and the full frontend asset directory +
`index.html` together (atomic swap for the frontend, matching every other package's frontend rollback here).

### After restoration

Re-hash the restored controller, `routes.php`, and frontend asset set and verify they match the PRE-P10
manifest exactly (post-restore integrity check). For the frontend, additionally verify every asset the
restored `index.html` references returns 200 before considering the rollback complete.

* **Data already written:** none — every value in the report (columns, quantities, invoice numbers, BILL
  AMT.) is computed fresh from `vehicle_plan_orders`/`vehicle_plan_order_items`/`orders`/`invoices`/`products`
  on every request; nothing is stored, nothing to unwind. CASH/ONLINE/BALANCE/TOTAL/REMARK are never written
  by this package (reserved for handwritten entry, off-system).
* **P9 (and every earlier package) is untouched by this procedure** — the backup and restore target only the
  three files P10 itself deployed, at their P10-deploy-time state; `document_seller_snapshots`,
  `DocumentBuilder.php`, `CompanyController.php`, and P9's own frontend content are never read or written by
  this rollback.
* This procedure is valid only against the specific PRE-P10/EXPECTED POST-P10 manifests produced at THIS
  deployment. It is not evergreen — invoking it later requires the same three-way check against whatever is
  live then, not an assumption carried forward from this document.

## Owner inputs

None required beyond the standard deploy approval and the QA above — this package invents no data, reads
only already-existing tables, and its export/route/role model matches the existing summary report exactly.
