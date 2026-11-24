# P37 — Vehicle Plans: multi-salesperson + specific-date order filters, invoice numbers in the summary, per-vehicle download
**Status 2026-11-07: implemented and tested locally; PACKAGED, NOT DEPLOYED.** No production access of any kind (no SSH, no query).
The VPS, coupgrade.com and the CRM were not touched. Production = `sadms.shop` on Hostinger shared hosting, SSH alias
`sadms-hostinger`, app root `~/domains/sadms.shop` (from the P36 tools and deployment log — not re-verified remotely in this session).

## 1. Baseline (evidence, not assumption)
* The latest **deployed** release is **P36** (CA export, deployed 2026-11-02, `DEPLOYMENT_LOG.md`), on top of P35. P35 is not the latest.
* Baseline tree: `work/P36_ca_export_sales_import_v5/tree`, copied to `work/P37_…/tree` (work) and `baseline_tree_P36` (pristine).
  `src/` of the baseline = P36's `EXPECTED_SRC_AFTER_P36.sha256` (107 files, verified by the build script); routes.php `bd196252…`; live index.html `7ee514a3…`.
* Nothing newer than P36 exists in the release log or the work directories.

## 2. What changes (3 backend files + frontend; no migration, no data change)
| File | P36 | Change |
|---|---|---|
| `src/Http/Controllers/VehiclePlanController.php` | see `backend/BASELINE_FILES.sha256` | `eligible-orders`: `salesExecutiveIds` (comma-separated ids, OR; legacy `salesExecutiveId` still accepted); explicit `dateMode=range\|specific` + `orderDates` (OR of India-day ranges, de-duplicated, max 62; range and dates together → 422, never silently combined); new read-only `eligible-salespersons` (active ones + inactive/deleted ones that still own candidate orders, flagged) |
| `src/Http/Controllers/VehiclePlanSummaryController.php` | idem | `planId` + `vehicleId` on `vehicle_id`-carrying summary rows; Detailed Items rows carry `invoiceNumbers`; "Not generated" instead of "—" in every invoice cell and the report note; new `GET /reports/vehicle-plan-summary/vehicle-export.xlsx` (one vehicle) |
| `src/routes.php` | `bd196252…` | two new routes: `/vehicle-plans/eligible-salespersons`, `/reports/vehicle-plan-summary/vehicle-export.xlsx` (SUPER_ADMIN) |
| frontend build | `7ee514a3…` | Salesperson searchable multi-select (chips, remove, Clear all); Date range / Specific dates mode with chips; Today/Yesterday/All reset to range; Summary: "Plan / Trip Date" label, plan narrowing, one group + download per vehicle, Invoice Number column in Detailed Items; EN/HI/MR strings |

**No migration** — every field needed already exists (`orders.sales_executive_id`, `orders.order_date`, `invoices.order_id/invoice_number`, `vehicle_plans.vehicle_id/plan_date/driver_*`).
Not touched: dispatch, loading checks, stock, payments, credit notes, reconciliation, enforcement settings, saved exports, historical records.

## 3. Behaviour in short
* **Create Vehicle Plan:** any/several/all salespersons (by id; two people named alike stay separate; none = all, so orders of inactive/deleted salespersons stay visible); order date = range **or** specific dates (3, 5, 7 Nov…), India business days, same `orders.order_date` field as P35; Plan Date stays separate. Same filters feed the list, counts, pagination, "Select all matching" and the selection-pruning check; the save still re-validates every order under lock (P35 rules unchanged, re-plan mode unchanged).
* **Summary:** Client Report/print/Excel already showed INVOICE NO. (from `invoices`, separate query — cannot duplicate rows); the Detailed Items table and its data now do too, next to the existing Order No column. An order without an invoice shows **Not generated**. Saving a plan never creates an invoice; a re-planned order shows its one original invoice.
* **Per vehicle:** Summary filters (Plan/Trip Date, vehicle, plan) → one card per vehicle with **Download this vehicle's summary**. The file (`vehicle-plan-summary_<REG>_<from>[_to_<to>][_<plan>].xlsx`) has company, vehicle, period; per plan: number, date, status, that plan's driver, one row per order (Order No., Invoice No., retailer, salesman, quantity by unit, weight, bill amount, invoice amount), plan subtotal; vehicle totals (plans, order rows across trips, unique orders, quantity per unit — units never added, weight, unique-order bill total, unique-invoice total) and a second sheet "Order Details" (existing layout). Bill amount repeats for an order on two trips — hence the unique totals. Delivered/returned figures are not part of this planning report and are not shown. All matching plans are included (not a page); empty selection gives a file saying so.

## 4. Order of installation / rollback
Backend first (controllers, then routes.php), frontend last (an old page works with the new backend: old parameters still accepted; a new page needs the new backend). Rollback is the reverse: index.html, routes.php, SummaryController, PlanController. Nothing to undo in data (P37 writes nothing).

## 5. Deployment — on the server, from the staged package (after owner approval §A and an all-clear from other sessions)
```
cd ~/release_staging/P37_VEHICLE_PLAN_FILTERS_INVOICES_VEHICLE_SUMMARY_2026-11-07
bash tools/1_preflight_readonly.sh                 # PREFLIGHT: ALL PASS — read-only. FAIL → stop (no backup, no rollback)
BK=$(bash tools/2_backup_before_release.sh)        # verified backup: DB dump, counts, src/, index.html, the 3 replaced files
bash tools/3_install_backend.sh "$BK"              # 2 controllers, routes.php; routes 401 in 5 rounds + read-only functional check (else exit 6)
bash tools/4_install_frontend.sh                   # new assets, index.html last (refuses unless live index is P36's)
bash tools/5_post_deploy_server_check.sh "$BK"     # SERVER CHECK: ALL PASS — run once
```
Upload: `COPYFILE_DISABLE=1 tar | ssh sadms-hostinger` (umask 077), compare the archive sha256, `sha256sum -c SHA256SUMS`. Tools set mode 644, avoid process substitution.
`tools/p37_check.php` runs the INSTALLED code per company in a READ ONLY transaction (6 checks: new methods + routes; specific-date SQL; salesperson SQL; a real single-vehicle workbook; invoice numbers = invoices table; nothing written).

## 6. Rollback
`bash tools/9_rollback.sh "$BK" --check` (read-only guard) then `bash tools/9_rollback.sh "$BK"` only if the check passes. It refuses if a newer release backup exists, a live src file is neither P36 nor P37, routes.php/index.html are neither, or a P36 file is missing. Restores index.html → routes.php → SummaryController → PlanController, verifies src/ = P36 (107 files), routes 401. Backup kept (moved to `rolled_back/`). New assets stay, unreferenced.

## 7. Tests actually run (see `evidence/`, `tests/`)
| Suite | Result |
|---|---|
| `test_vehicle_plan_p37.php` (new; real HTTP, 81 checks: salespersons one/many/all/duplicate names/inactive/deleted/foreign/injection; dates single/multiple/range/Today/Yesterday/All, India boundaries 00:10 & 23:50 & 18:29 UTC, dedupe, mode conflicts, plan date independent; combined OR/AND, pages, select-all→save, conflicts; re-plan mode; invoices dispatched vs Packed, original invoice on a second trip, no duplicate rows, mixed KG+NOS, driver per plan, per-vehicle files incl. planId narrowing, empty, bad/foreign ids, 401/403/404, read-only fingerprint; and the exported workbook itself: unit totals = database sums, plan subtotals, a vehicle with 30 orders over 4 plans fully present, one invoice on two trips counted once in the unique total) | 81 passed, 0 failed (PHP 8.5, MySQL 9.7 strict, production-structure schema + migrations to 2026_10_23) |
| `test_vehicle_plan_readiness_p35.php` (P35 regression incl. dispatch/loading gate/concurrency) | 88 passed, 0 failed on the P37 tree |
| summary suites (`…summary`, `_client_report`, `_combined_export`, `_planned_trip`, `_xlsx_roundtrip`) | 84 passed, 0 failed (two assertions updated "—" → "Not generated") |
| **PHP 8.2.33 + MariaDB 11.8** (production's versions; own containers, READ COMMITTED, production sql_mode): the same P37 suite and P35 regression | 81 passed, 0 failed; 88 passed, 0 failed (`evidence/backend_p37_and_p35_php82_mariadb118.txt`) |
| **Deployment rehearsal** on a simulated server (Linux, no /dev/fd, own MariaDB; `evidence/rehearsal_P37.log`, `package_tools_local/`): refusals, 3 preflight STOPs, steps 1–5 ALL PASS (functional check 12/12 for 2 companies), data counts identical, step 5 fails on an unreadable asset and on a changed routes.php, rollback guards refuse (other frontend / newer backup / routes change), rollback returns src/ to exactly P36 and index to 7ee514a3, redeploy ALL PASS, 90 files at mode 644 | passed (rc 0) |
| frontend `tsc --noEmit` + `vitest run` (102 files) | clean; 1138 passed (new: multi-select, dates, vehicle groups/downloads, invoice column) |
Not run / limits: the summary suites ran on PHP 8.5 only; other older `test_vehicle_plan_*` suites fail identically on the P36 baseline and on this tree because their shared local databases are stale (not a regression; not used as evidence). No test against production data or a production-sized database. The rehearsal ran against the synthetic test data only, not a production-sized database. Hindi/Marathi strings are machine-assisted wording to be read by a native speaker.

## 8. Known failures and untested areas — read before approving (this is NOT "the whole suite passes")
* **Pre-existing baseline failures, unchanged by P37** (identical numbers on the pristine P36 tree and on this tree; cause: the shared local test databases those suites point at are stale): `test_vehicle_plan_admin_driver_snapshot_totals` 3 pass / 21 fail, `…_order_items` 6/16, `…_snapshot_reads` 2/14, `…_release` 0/27, `…_replan_add` 7/26, `…_stops` 0 pass (P36 baseline: fatal error), `…_detail_previous_plan` 0/5; `test_vehicle_plan_controller.php` hangs in this environment. The remaining older `test_vehicle_plan_*`, `test_trip_*`, `test_delivery_*` suites were **not run** in this session. None of these is evidence for or against P37. See `BASELINE_FAILURES.md`.
* **What was run and passed:** the new P37 suite (81), the P35 regression suite on a production-structure schema (88, also on PHP 8.2/MariaDB 11.8), five vehicle-plan-summary suites (84), frontend type check and the full frontend suite (1138), and the deployment rehearsal. Nothing else is claimed.
* **Production-scale performance has NOT been tested.** Tests used tens of orders (largest: one vehicle, 30 orders over 4 plans). Bounds built in: at most 200 salesperson ids and 62 specific dates per request, "select all" ≤ 500 orders (unchanged), per-vehicle file ≤ 400 plans, one batched invoice query per export (never per row), whole workbook built in memory. Production's `orders`/`invoices` sizes and the speed of the new `eligible-salespersons` query (an EXISTS over candidate orders) were not measured; the preflight prints nothing about them. If the new picker or a vehicle download feels slow on the real data, rollback is the guarded procedure in §6.
* The deployment rehearsal ran on a simulated host with synthetic data, not on `sadms-hostinger`; Hostinger-specific behaviour (CDN self-redirects, file modes) is handled by the same helpers P35/P36 used but was not exercised against the real host by this session.

## A. Approval wording
The exact wording is in **`APPROVAL_WORDING.md`** (next to this file, deliberately outside `SHA256SUMS` because it quotes the hash of `SHA256SUMS`). Copy it exactly.
Before it can be used: (1) obtain a fresh all-clear from the relevant active sessions; (2) `tools/1_preflight_readonly.sh` — run on the server — proves the real host, path, domain mapping, the exact P36 files and the absence of a later deployment; if anything differs, STOP and report, nothing is overwritten.
