# P28a — deployment log (sadms.shop)

**Owner approval (2026-10-15, exact MANIFEST §A wording):** "I approve deployment of P28A_TRIP_RECONCILIATION_VIEW_2026-10-13 to
sadms.shop … Do not change coupgrade.com." coupgrade.com and the CRM untouched. No migration. No business data changed by the
deployment; no production test transaction.

| Step | Time (UTC, 2026-10-15) | Result |
|---|---|---|
| Upload | 06:25:51–52 | `~/release_staging/P28A_TRIP_RECONCILIATION_VIEW_2026-10-13/` (mode 700); 207/207 checksums OK on the server; no `._*` files |
| 1 Preflight (read-only; the fresh live comparison) | 06:25:57 | ALL PASS — live src/ = recorded P27 state (97 files), index.php 52bb17d4 (P25), index.html 0d0b13e4 (P27), 62 new assets / 0 clashes, PHP 8.2, ledger 30, 0 fractional return records |
| 2 Backup | 06:26:09 | `~/sadms_release_backups/pre_p28a_20261015_062609Z/` (DB dump 5.6 MB, src, index.html, replaced files; BACKUP_SHA256SUMS OK). Counts: orders 1876, invoices 1636, order_items 4777, payments 5, credit_notes 0, stock_movements 4620, returns 0, delivery_events 14, ledger 30 |
| 4 Backend | 06:26:25 | TripStockReconciliationService 3e6e69f0, TripStockReconciliationController 2f09a888, DeliveryReconciliationService 8d46de20, DeliveryReturnService aca17245, VehiclePlanService 1ec93840, routes.php 05dbecc6 (last); installed = package |
| 5 Frontend | 06:26:36 | 62 assets added, 18 identical; index.html 0d0b13e4 → **40ab1939** |
| 6 Server check | 06:26:44 | ALL PASS — whole src/ = expected after P28a (99 files, 0 differences), no leftovers, nothing removed, counts only grew by normal use (orders +1, order_items +3), ledger 30 |
| **Incident: homepage 403** | 06:26:36 → **06:27:21** (~45 s) | Found by the extra anonymous check after step 6. Cause: the package was extracted on the server with `umask 077`, and steps 4/5 copy with `cp -p`, so `index.html` and the 62 new assets were installed **mode 600** (not readable by the web server; earlier files are 644). Fix: `chmod 644` on exactly the 63 frontend files of this upload (contents re-verified = package) at 06:27:21; the 6 backend files (worked, PHP runs as the owner) aligned to 644 at 06:27:48. No rollback needed. |
| 6 again | 06:27:48 | ALL PASS |
| Anonymous checks | 06:27–06:29 | homepage 200 serving index.html 40ab1939; all 62 new assets 200; `/api/v1/vehicle-plans/{id}/stock-reconciliation` and `/report.xlsx` 401 without sign-in; `/api/v1/orders` 401 |
| Error log | 06:30 | `~/domains/sadms.shop/error_log` last written 2026-09-07; no entry dated 15 Oct |

**Pending (owner, signed in):** `POST_DEPLOY_CHECKLIST.md`.
**Rollback** (only while P28a is the installed state; refuses after P28b): `bash tools/9_rollback.sh ~/sadms_release_backups/pre_p28a_20261015_062609Z`.
**Lesson carried into P28b:** its install tools must set file modes explicitly (see P28b package) — the rehearsals extracted with the
default umask and could not show this.

## Post-deployment checks (2026-10-15)

| # | Check | Result | By |
|---|---|---|---|
| 1–4 | Desktop Trip Stock Reconciliation card; drill-down of the cancelled test order on VP/2026-27/00008 | Checked | Owner |
| 6 | Print / Save PDF preview | Checked | Owner |
| 6 | Reconciliation Excel: all four sheets inspected; the cancelled order's figures match the screen | Checked — **formatting defect: column A excessively wide on all four sheets** (auto-size measured the title lines A1–A4). Fix prepared in P28b (widths from the table only; every cell value and number format byte-identical, `P28b evidence/excel_column_width_fix_before_after.log`). P28a's deployed export is unchanged until then | Owner |
| 7 | Phone layout | Confirmed | Owner |
| 5 | A genuine delivery order's trip figures vs its order-level Delivery Reconciliation (deployed code's own read models, read-only session) | **SO/2026-27/01724** (partial delivery, VP/2026-27/00018) and **SO/2026-27/00810** (full, VP/2026-27/00013): every line matches (delivered, not accepted, pending return). **SO/2026-27/00319** (VP/2026-27/00009): **mismatch** — delivered through the older whole-order route (no per-line record): the order card shows it delivered, the trip view shows 0 delivered and counts it as not attempted. Display only; 3 such orders on trips (SO/00290, 00165, 00319, all on still-DISPATCHED trips VP/00006, 00007, 00009). Fix prepared in P28b (same display rule as the order card). `postdeploy_check5_*.txt` | Read-only check |
| 8a | **KG decimal validation** on a real order, without submitting: SO/2026-27/01724 → Delivery Reconciliation → Receive Rejected Return → Receive Qty for BHAGAR `1.0005` → expect "KG: at most 3 decimals" and the button disabled; then Back | **Observed — KG validation message only** (owner, live, not submitted; confirmed 2026-10-17): `1.0005` showed **"KG: at most 2 decimals"** and the submit button appeared disabled. The expected text ("3 decimals") was wrong: the limit comes from the unit's `decimal_places`, and production KG = **2** (read-only check 2026-10-17T17:10:03Z, `postdeploy_check8a_kg_decimal_places_readonly.txt`; both KG lines of SO/01724 resolve to 2; setting not changed). `1.0005` is refused under either limit. **Limitation:** disposition and reason were also empty, so this observation does not show that the decimal rule alone disabled submission — that is evidenced by the automated tests (8c; frontend P28a-1…P28a-5) | Owner |
| 8b | **BAG/PCS "whole numbers only"** screen check signed in | **Not available in production**: no BAG or PCS line is pending return (the only pending lines, on SO/2026-27/01724, are KG). Not performed; not claimed | — |
| 8c | Automated coverage of the BAG/PCS rule (recorded separately from 8a) | Deployed DeliveryReturnService = aca17245 (server check). Backend `test_trip_stock_reconciliation.php` section E (0.5 BAG → 422 "whole numbers only", stock unchanged; 1 BAG accepted; mixed request refused as a whole; historical fractional row shown as recorded) and section H (exact fractional remainder accepted only with an existing fractional record of the same line; 0.25 BAG refused) — 51/51 on the P28a package, PHP 8.5 and 8.2.33. Frontend `DeliveryReconciliationSection.test.tsx` P28a-1…P28a-5 (0.5 BAG refused in the dialog, nothing posted; 2 BAG posted; exact fractional remainder; unit shown; historical note) — vitest 949/949. Production has 0 existing fractional return records, so the exception has nothing to apply to | Automated (local) |

## P28a acceptance (recorded 2026-10-17)

**Accepted by the owner with two known display defects** — not an unconditional pass:

- **Passed:** 1–4 (desktop card, drill-down), 6 (print / PDF), 7 (phone), 5 for SO/01724 and SO/00810 (every line matches).
- **Defect 1 (check 6, Excel):** column A excessively wide on all four sheets. Display only; values unaffected. Fix packaged in P28b (TripStockReconciliationController 05c85791). Remains in production until P28b.
- **Defect 2 (check 5, trip view):** orders delivered by the older whole-order route (SO/00290, 00165, 00319) show 0 delivered / not attempted on the trip view. Display only; no stock or money effect. Fix packaged in P28b (TripStockReconciliationService ca3a1af9; P28b test W). Remains in production until P28b.
- **8a:** KG validation message observed ("at most 2 decimals"; production KG = 2), with the limitation recorded above.
- **8b:** BAG/PCS live check **not performed** — no BAG/PCS line pending return in production. Not claimed.
- **8c:** BAG/PCS rule covered by automated tests only (local).
