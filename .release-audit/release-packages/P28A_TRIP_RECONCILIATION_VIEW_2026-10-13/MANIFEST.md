# P28a — Trip Stock Reconciliation: read-only trip view + report, and the whole-unit rule on Receive Rejected Return

**Status: PACKAGED, NOT DEPLOYED.** Prepared 2026-10-13. Scope: **sadms.shop only.** Deploy only on the owner's
explicit approval (§A). coupgrade.com and the CRM are out of scope. Design: `work/P28_trip_stock_reconciliation_design/DESIGN.md`
(revision 2, owner decisions D1–D4 confirmed). Later-phase dependencies: `PHASE_DEPENDENCIES.md`.

**Accurate label:** the new trip view and its report are **read-only**. P28a also contains **one behaviour change**:
Receive Rejected Return refuses a quantity that breaks the product unit's whole-unit rule (e.g. 0.5 BAG), on the
server and in the dialog. One narrow exception, so an older fractional record is never stranded: the exact remaining
pending quantity is accepted only when an existing record of that same line is itself fractional (e.g. 0.5 BAG
left after an older 1.5 BAG record); a new fractional BAG/PCS return on a clean line is always refused. Existing records are never modified; they are displayed as recorded and flagged.

| Layer | Change |
|---|---|
| Backend | 6 files (`backend/DEPLOY_FILES.sha256`): **new** `src/Domain/TripStockReconciliationService.php` (3e6e69f0…), **new** `src/Http/Controllers/TripStockReconciliationController.php` (2f09a888…); `src/Domain/DeliveryReconciliationService.php` (8d46de20…, additive fields only), `src/Domain/DeliveryReturnService.php` (aca17245…, whole-unit rule), `src/Domain/VehiclePlanService.php` (1ec93840…, clearer re-plan refusal text, same rule), `src/routes.php` (05dbecc6…, two GET routes). Diffs: `backend/patches/` |
| Frontend | 5 source files (`frontend/src_patches/`) → build `index.html` **40ab1939…**, 62 new assets (`frontend/NEW_ASSETS.txt`), 18 identical to live, 0 clashes; 71 source maps kept out of `dist/` |
| Database | **no migration, no data change.** Ledger stays 30. The new endpoints only read. |

Baseline = production after P27 **as recorded** in the P27 deployment evidence (`P27_deploy_evidence_tmp/`: live src
hashes taken 2026-10-13 07:00 UTC before P27, plus P27's installed hashes and post-deploy server check at 07:05 UTC).
This is a recorded baseline, **not a fresh live comparison**; step 1 of this package performs that fresh comparison on
the server and refuses on any difference. Expected: `src/` = `backend/EXPECTED_PRODUCTION_SRC.sha256`
(97 files), `public_html/index.php` 52bb17d4… (P25), `index.html` 0d0b13e4…. Built in
`work/P28a_trip_reconciliation_view/tree`, a copy of `work/P28_trip_stock_reconciliation_design/baseline_tree` = the
P27 work tree **with P25's AuthController, RetailerController and index.php restored** (the raw P27 work tree still has
the pre-P25 versions; packaging from it would roll back P25). Nothing in production was accessed.

## 1. What changes

* **Vehicle Plans → plan (DISPATCHED or COMPLETED) → Trip Stock Reconciliation** (new card, Super Admin only):
  vehicle, driver, godown, trip time (IST); per product **and unit**: planned, delivered, not accepted, restocked,
  written off, pending return, not attempted; click a product for its orders and each delivery attempt; the trip's
  physical returns. Never says "loaded" (loading is not recorded yet); "not attempted" is labelled a calculation,
  not a return record; a cancelled order is shown as "restored by cancellation, not verified". Recorded quantities
  are never rounded for display (2.5 BAG shows 2.5, also in Excel).
* **Print / Save PDF** and **Reconciliation Excel** (4 sheets: Product Summary, Order Lines, Delivery Attempts,
  Returns). The Vehicle Plan Summary is unchanged and stays the planning/loading document.
* **Receive Rejected Return:** whole-unit rule (units.decimal_places, as the driver's Delivered screen already
  uses); unit shown in the Pending column; historical fractional entries carry the note "Recorded before whole-unit
  checking was added — shown exactly as recorded". A retry of a request recorded before P28a still replays.
* **Re-plan refusal** for goods still not back from an earlier trip names the product (was "remaining quantity
  changed to zero"); same 409, same rule.
* **Unchanged:** cancellation (P26 guards), all stock movements, invoices, payments, credit notes, refunds, Complete
  Plan, driver screens, Close / Release actions, roles.

## 2. Tests

| | Result | Evidence |
|---|---|---|
| New `test_trip_stock_reconciliation.php` (real HTTP, synthetic data): owner example (10 / 5 / 4 / 1), unattempted stop, same product in two orders, BAG vs KG, two trips for one order, Cancel Delivery then cancel order, whole-unit rule incl. mixed request, replay of a pre-P28a fractional request, exact-remainder exception, historical row byte-identical, wrong role / tenant / plan, Excel sheets / headers / no rounding, GET view + report write nothing (8-table fingerprint) | **51/51** — MariaDB 11.8.9 with local PHP 8.5, and with PHP **8.2.33** (compatibility evidence; production last observed on PHP **8.2.34**, preflight 2026-10-11 — not an exact version match) | `evidence/backend_suite_P28a_mariadb.log`, `evidence/php82_lint_and_trip_test.log` |
| Full backend suite, same server, same day | P28a **81 of 82 files, 1,778 assertions**; unchanged baseline **80 of 81, 1,727**. Per-file results identical except the new test (+51). The one failing file on both: `test_ca_sales_export.php`, which resets its DB on port 3306 only | `evidence/backend_suite_P28a_mariadb.log`, `evidence/backend_suite_BASELINE_P27_mariadb.log` |
| `test_ca_sales_export.php` on port 3306 | 45 passed, 1 failed on **both** trees — the known "rate mismatch" failure of the undeployed GST package (P27 MANIFEST §2) | `evidence/ca_export_test_*` |
| Test-environment change | `test_delivery6a_schema.sql` gains the production `units` table (empty there → default 3 decimals → prior behaviour) | `tests_not_deployed/backend/test_delivery6a_schema.sql.diff` |
| Frontend | `tsc` clean; full vitest **949/949** (new: TripStockReconciliationSection 11; DeliveryReconciliationSection P28a block 5) | `evidence/frontend_tsc_P28a.log`, `evidence/frontend_vitest_P28a.log` |
| Build | `VITE_API_URL=https://sadms.shop/api/v1`; the unchanged baseline rebuilds byte-for-byte to live **0d0b13e4** (build environment = production's); package build = tested candidate; no `localhost:4000` in any uploaded file | `evidence/frontend_build_*` |
| Deployment rehearsal (PHP 8.2.33 container — production is 8.2.34, production layout after P27, clone of synthetic sim_prod) | preflight ALL PASS (62 new assets, 0 clashes); frontend-before-backend refused; backup → backend → second install refused → frontend → server check ALL PASS (99 src files exact); a tampered src file makes step 6 FAIL; route probe: new routes 404 before, **401 after install**, 404 after rollback, 401 after redeploy; rollback restored 0d0b13e4 and the four baselines and moved the two new files out; post-rollback preflight fails only the asset line (assets stay on disk); redeploy ALL PASS | `evidence/rehearsal_P28a.log`, `tests_not_deployed/local_tools/rehearse_P28a.sh` |
| Working local preview (real API + build, fictional data) | desktop, drill-down, mobile, print PDF, Excel, whole-unit refusal, historical flag | `work/P28a_trip_reconciliation_view/preview_local/` |

## 3. Deployment (owner approval required)

Upload this folder to `~/release_staging/`, then on the server:

1. `bash tools/1_preflight_readonly.sh` — all PASS (INFO: count of existing fractional returns that will be flagged).
2. `bash tools/2_backup_before_release.sh` → note the backup directory.
3. *(no step 3: no migration)*
4. `bash tools/4_install_backend.sh` — new classes first, `routes.php` last.
5. `bash tools/5_install_frontend.sh` — only after step 4; assets first, `index.html` last.
6. `bash tools/6_post_deploy_server_check.sh <backup dir>` — all PASS.
7. Owner checks: `POST_DEPLOY_CHECKLIST.md`.

## 4. Rollback

`bash tools/9_rollback.sh <backup dir>` — `index.html` first, then `routes.php`, VehiclePlanService, DeliveryReturnService,
DeliveryReconciliationService from the backup, then the two new files are moved into the backup directory. No
database step. Returns recorded while P28a was live are ordinary rows and stay. The 62 new assets stay on disk.
**Guard (added 2026-10-14):** the rollback first checks that live `src/` is exactly the P28a state and that migration M12
(P28b) is absent, and refuses otherwise — so it can never be run over P28b and remove P28b's protections. Earlier
packages' rollback tools (e.g. P26) check only their own backup; P28b's step 8 retires them on the server.

## 5. Remaining limitations

`PHASE_DEPENDENCIES.md`: unattempted goods not yet receivable (P28b); cancellation of a vehicle-dispatched order still
restores stock without a receipt exactly as today — its guard ships with the receipt workflow in P28b; loading not
recorded (P28d); the existing Delivery Reconciliation card's UTC-as-local time display is unchanged.

## A. Approval wording (owner)

> **I approve deployment of P28A_TRIP_RECONCILIATION_VIEW_2026-10-13 to sadms.shop: the two new backend files TripStockReconciliationService.php (3e6e69f0) and TripStockReconciliationController.php (2f09a888), the updated DeliveryReconciliationService.php (8d46de20), DeliveryReturnService.php (aca17245), VehiclePlanService.php (1ec93840) and routes.php (05dbecc6), and the frontend build index.html 40ab1939. This adds the read-only Trip Stock Reconciliation view and report, and the whole-unit rule on Receive Rejected Return. No migration. Backup first, backend before frontend, follow the package steps in order, stop and roll back on any failed check. Do not change coupgrade.com.**
