# Vehicle Plan Summary — main export "Order Details" layout change (2026-09-24)

> **2026-09-25 — superseded on production** by the export fixes (AutoFilter range, real dates, compact print),
> controller `86d40235…`, deployed 2026-09-24T21:05:35Z — see `release-packages/DEPLOYMENT_LOG.md`. This record is
> kept as-is for history; do not redeploy the `c7729b92…` file.

**Status: LIVE on production as of 2026-09-24T18:33:02Z.** Deployed exactly as prepared below (single-file
replace, checksum `c7729b9207173a32e1a85064849752e056d75e2d4910027087d4ee27506ff61a`, verified byte-for-byte
before and after). See `DEPLOYMENT_LOG.md`'s own "MAIN EXPORT 'ORDER DETAILS' LAYOUT CHANGE" entry for the
full deployment record. **The owner's own authenticated download/visual check of the real workbook remains
pending** — not performed by this task (no session available, none fabricated).

## What changed

`VehiclePlanSummaryController.php`'s main "Download Excel" export (`export()` → `buildWorkbook()`) keeps its
first worksheet ("Vehicle Plan Summary") **byte-for-byte unchanged**. Its second worksheet, "Order Details",
is **intentionally replaced**: the old one-row-per-order-item layout is gone, replaced by
`buildCombinedOrderDetailSheet()` — one continuous, date-wise table combining every matching order across
every plan/trip in the filtered range, in the paper-report format, with no need to open individual plans or
use the separate "Client Report" button (`clientReportExport()`, unchanged, still available).

The on-screen "Detailed Items" tab (`orderDetails()` → `buildOrderDetails()` → `presentDetailItem()`) is a
**separate JSON data path, not touched** — it still returns the original per-item rows.

## Real bug found and fixed during this work

The first working draft used PHP's `+` array-union operator to attach `planDate`/`planNumber`/a new
continuous `srNo` onto each flattened row. `+` keeps the **first** occurrence of a colliding key — and each
row already carried its own `srNo` (reset to 1 per plan by the existing, unchanged `buildClientReport()`) —
so the continuous numbering was silently discarded, and every plan's rows restarted at 1. Caught by the
automated round-trip test, not assumed correct. Fixed with `array_merge()` (later keys win).

## Design decisions worth recording

* **Row model**: one row per order **per trip** (matching the existing Client Report's own membership-level
  rows) — a split order gets two separate, dated rows, each showing only that trip's own planned quantity,
  marked with `†`.
* **Product columns**: the exact existing `clientProductColumns()` — the report-wide union across the whole
  filtered range (not per-plan), recalculated fresh every request, zero hard-coded names. Reused verbatim,
  not reimplemented.
* **Two distinct totals rows, not one**: `TOTAL` sums each product/unit column in its own unit (never
  combined) with `BILL AMT.` left blank; `UNIQUE-ORDER BILL TOTAL` is the sheet's one combined bill figure,
  deduplicated by order id so a split order is never counted twice. Verified both by unit test and by hand
  in the generated sample (4500 + 1250.50 + 3000 + 875.25 = 9625.75, the split order's 3000 counted once).
* **Freeze/filter/print**: `freezePane` at the first product column + first data row (freezes identifying
  columns A-F and all header rows together); `setAutoFilter` on the leaf header row; landscape A4, repeated
  header rows, fit-to-width when ≤6 product columns (`CLIENT_XLSX_FIT_PRODUCTS`, unchanged constant), else
  horizontal pagination with columns A-F repeated — same thresholds the existing per-plan Client Report sheet
  already used, reused rather than re-invented.
* **Plan cap**: the main export keeps using the existing, larger `guardPlanCount()`/`MAX_PLANS` (3000), never
  the separate Client Report button's own tighter `MAX_CLIENT_REPORT_PLANS` (100, one-sheet-per-plan reason
  that doesn't apply to a single continuous table) — verified directly (120 plans, no refusal).

## Files changed

| File | New sha256 | Change |
|---|---|---|
| `src/Http/Controllers/VehiclePlanSummaryController.php` | `c7729b9207173a32e1a85064849752e056d75e2d4910027087d4ee27506ff61a` | `buildWorkbook()` updated; `buildOrderDetailSheet()` removed (dead code after the change); new `buildCombinedOrderDetailSheet()` added. `clientReportExport()`/`buildClientReportWorkbook()`/`buildClientReportSheets()` (the separate button) and `orderDetails()`/`buildOrderDetails()` (on-screen tab) **untouched**. |
| `test_vehicle_plan_summary_xlsx_roundtrip.php` | `f2366926328245fd70e1b9d2db1658d06da20cb000e7e017d74b31e36f4406cc` | Order Details assertions rewritten for the new layout; Summary sheet assertions unchanged. |
| `test_vehicle_plan_summary.php` | `9960a32d7ab3ad375b1289024a46a3301881c59362c0c1c563e64382e64a34d0` | Checks I, K, P, "Removed…" rewritten for the new layout. |
| `test_vehicle_plan_summary_planned_trip.php` | `4c0b25d76e79111ded01441861da76f7f496a9a9e72eb71ea3d21f43f0aa67ae` | Checks A2, B, C, D, E, J, K, K2, L rewritten (Order Details assertions only — Summary sheet and JSON assertions unchanged). |
| `test_vehicle_plan_summary_client_report.php` | `53aded0ec9731e02f7c4c89330807546b9400868a3318c016c05c53dc822af9e` | One check's now-invalid "item rows = sheet rows" comparison replaced with a valid order-row-count comparison. |
| `test_vehicle_plan_summary_combined_export.php` | `7cb678aaf4fccbe135be4464320fcac400d3c28e387aff51156695d04a0ff253` | **New file** — 9 checks specific to the combined-table behaviors: continuous SR NO. across plans/dates, split-order rows, Unique-order bill total dedup (both split and non-split), blank collection columns on both totals rows, mixed units, missing invoice, empty results, filter-dependent columns, the relaxed plan cap. |

**`src/routes.php` was not touched** — no route change, P4/P5/P6 remain exactly as previously deferred.

## Test results

**81/81 passing** across all 5 files (20 + 14 + 17 + 21 + 9). No other test suite was re-run — nothing
outside this one controller/its own tests was touched.

## Sample workbook

`sample_vehicle_plan_export_2026-09-24.xlsx` (in this same `.release-audit/` directory) — generated from a
realistic local fixture (2 plans yesterday incl. mixed units of one product, 2 plans today incl. a genuine
split order via the real released-for-replan pattern, one order with no invoice yet), inspected cell-by-cell
and structurally (freeze pane, autofilter, merges, borders, page setup) — matches the design exactly.
**Contains only synthetic local test data, not real production data.**

## Production deployment checkpoint — EXECUTED 2026-09-24T18:33:02Z (see `DEPLOYMENT_LOG.md` for the full record)

* **Scope**: one file, `src/Http/Controllers/VehiclePlanSummaryController.php` — a straight replace of the
  file P10 already deployed (production's current checksum, per `DEPLOYMENT_LOG.md`'s P10 entry:
  `9d2c0cf2a5a880f2ea654b7375537390b733f1371285b395329cfc17e5ca5a7b`) with this new checksum
  (`c7729b9207173a32e1a85064849752e056d75e2d4910027087d4ee27506ff61a`). No migration, no route change, no
  frontend change (this is a backend-only, server-side XLSX-generation change — nothing in the frontend
  build references this file).
* **Verify before deploying** (same discipline as every prior checkpoint this engagement has used): pull the
  actual live file fresh and confirm its checksum still matches `9d2c0cf2a5a8…` (no out-of-band drift since
  P10 deployed) before replacing it; back it up with a timestamped copy; stage and `php -l` the new file;
  confirm the class still loads via the real autoloader; deploy; re-verify the hash in place; confirm
  `routes.php`, P9's guard, P8's fields, and the frontend all remain unchanged (none of this touches them).
* **Read-only production checks after deploy**: `GET /reports/vehicle-plan-summary/export.xlsx` still
  returns 200/`application/vnd.openxmlformats-officedocument.spreadsheetml.sheet` for an authenticated
  request (owner check — no session was available here); the file the owner downloads should visually match
  `sample_vehicle_plan_export_2026-09-24.xlsx`'s structure against real data.
* **Rollback**: restore the pre-deploy backup of this one file. No database rollback needed (none was ever
  involved).
* **Not part of this scope, unaffected either way**: P4/P5/P6 remain deferred exactly as before (paid-invoice
  policy still unresolved); the separate "Client Report" button/endpoint and the on-screen "Detailed Items"
  tab are both untouched and still work exactly as they did.

Awaiting a specific go/no-go before any of this is deployed.
