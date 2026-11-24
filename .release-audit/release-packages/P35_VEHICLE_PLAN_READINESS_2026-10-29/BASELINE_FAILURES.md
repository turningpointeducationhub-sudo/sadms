# The 5 backend test files that fail in the local environment — what they are, and what they mean for P35

Logs (in `evidence/`):
* `baseline5_P34_vs_P35.log`: the 5 files, unchanged, run on the deployed **P34** tree and on **P35**, under REPEATABLE
  READ and READ COMMITTED.
* `adjusted3_P34_vs_P35.log`: three of them rerun with only their environment or stale expectation adjusted, on both
  trees. These are scratch copies; the tree and the package tests are unchanged.
* `suite_p35_final_RR_RC.log`: the P35, P28b, P28c, final P28d and dashboard-bookings tests under both isolation levels.

**Result:** P34 and P35 fail identically, assertion for assertion, under both isolation levels. That alone does not
prove the failures are harmless, so each is analysed below, and where possible it was made to run.

| # | File | Exact failing assertion(s) | Identical on unchanged P34? | Cause | Critical flow involved? |
|---|---|---|---|---|---|
| 1 | `test_ca_sales_export.php` | Fatal at setup: `Table 'sadms_ca_export_test.tenants' doesn't exist` (no assertion runs) | yes, RR and RC | **Test environment.** The bootstrap's own connection is hard-wired to port 3306 (`caxSeed()`), while the runner points the app at the test container (3335). The schema is built on one server and read on another. | **CA / invoice export (reporting).** Not vehicle planning, dispatch, stock, payments, returns, company isolation or permissions. |
| 2 | `test_dashboard_month_boundaries.php` | "test clock cannot be set from production code paths … no setter, header or reflection in deployable code: expected array ()" (123/124) | yes, RR and RC | **False positive.** The scan matches `/X-Test/i` in a doc comment of P34's `SalesReportService.php` ("Test hook (X-Test-Now in the local router only)"). There is no setter, header read or reflection in `src/`. | Security hygiene (no test clock reachable in production). Not a business flow. |
| 3 | `test_invoice_timestamp_timezone.php` | "3. session +00:00 / +05:30 … BND-1 export date: expected '2026-10-14', got '14-Oct-26'" (8/10) | yes, RR and RC | **Stale expectation.** P33 deliberately changed the CA export's date to the accountant sheet's text form `dd-Mmm-yy` (P33 MANIFEST, column I). 14-Oct-26 *is* the expected India date. | **Invoice dates.** Before the fix, the check stopped at BND-1, so BND-2..4 (the 18:30 UTC India-midnight cases) were never checked for snapshot, PDF or export. |
| 4 | `test_trip_p28c.php` | "L2 order first, correction while the order is in flight: reserved stays within stock (available >= 0)" (`stock 2, reserved 9, available -7`) and "L1/L2 exactly one side wins" (91/93) | yes, RR only | **Isolation-dependent concurrency case.** Under REPEATABLE READ, a concurrent order and stock correction can both pass their availability check (over-reservation). Under READ COMMITTED it passes 92/92 on both trees. | **Stock (reservation versus stock correction).** |
| 5 | `test_trip_returns_p28b.php` | "G0 three receipts waiting together … `[200,500,200]`" and "G3 three simultaneous receipts … `[200,422,500]`" (127/129) | yes, RR only | **Isolation-dependent concurrency case.** Under REPEATABLE READ, one of the simultaneous return receipts ends in a server error (500) instead of a clean refusal. Stock is still correct (+10 once, one record). Under READ COMMITTED it passes 129/129 on both trees. | **Returns (trip return receipts) and stock.** |

## Intermittent, seen once in the final full run: `test_document_history.php`
* **Failure:** "5. Real concurrent race: a company-settings update and an invoice dispatch on the same tenant never
  produce a mixed snapshot", with `dispatch must succeed: … 1020 Record has changed since last read in table
  'stock_movements'`.
* **Unchanged P34 shows the same thing.** In `document_history_x6.log` and `document_history_P34_x8.log`:

  | Tree | REPEATABLE READ | READ COMMITTED |
  |---|---|---|
  | P34 | failed 1 of 6, then 1 of 8 (an earlier unsaved run: 2 of 8), each time with the identical 1020 error | 6 of 6 pass |
  | P35 | 6 of 6 pass (plus the one failure in the full run) | 6 of 6 pass |

* **Cause:** MariaDB 11.8 refuses, under REPEATABLE READ only, to update a row changed after the transaction's
  snapshot (`innodb_snapshot_isolation`). The dispatch is then rolled back whole. No partial stock or invoice is
  written, but the request fails.
* **Production:** under READ COMMITTED this error cannot occur.
* **Critical flow:** dispatch and stock. This is a pre-existing REPEATABLE READ behaviour, like #4 and #5. It is not
  changed by P35.

## What was done to remove uncertainty
* **#1 run for real:** only the bootstrap's port was pointed at the test container. Result: **55/56 on both P34 and
  P35**. All export, history, tenant-isolation and HTTP-access checks pass. The one remaining assertion ("rate
  mismatch: line saved at 18% while the product is now 5% gets a non-blocking warning … expected 1, got 0") is already
  recorded in P33's MANIFEST §8 as belonging to the **undeployed GST package**. It fails identically on the production
  tree.
* **#2 run for real:** the scan reads the code without comments (`php_strip_whitespace`). Result: **124/124 on both
  trees**, so no test-clock hook is reachable in deployable code. Its two follow-up checks (DashboardController's clock
  is private and null by default; it reads only `?days=` and `?limit=`) now run and pass. They were skipped before.
* **#3 run for real:** the export date is expected in the P33 text format. Result: **10/10 on both trees**. All four
  boundaries (18:29:59, 18:30:00, 23:59:59 and 00:00:00 UTC) agree across the snapshot, the PDF and the export, under
  both session time zones.
* **#4 and #5 under production's isolation:** the production database runs **READ COMMITTED** (from the read-only
  report: "MariaDB 11.8.9, isolation READ-COMMITTED"). Under it, p28c passes 92/92 and p28b 129/129 on P34 and P35.

## Overlap with P35, and what remains uncertain
* **P35 does not touch the code these tests exercise:**
  * In `OrderService.php`, P35 only **adds** lines (79 added, 0 removed or changed): the switch check before a generic
    → Dispatched step, and the read/write of the setting. Stock reservation, stock correction, return receipts,
    invoice issue, the CA export and the dashboard clock are unchanged byte for byte. `SalesReportService`,
    `CaSalesExport*`, `InvoiceIssueSnapshot`, `DeliveryReturnService` and `DashboardController` are not in the package.
  * P35's changes to `VehiclePlanService` concern plan eligibility, saving, adding orders, and the member and crew
    checks at Dispatch. Dispatch's stock and invoice step is the same unchanged `OrderService::transition` call.
* **Positive evidence for the flows P35 does touch** (P35 tree):
  * P35 suite 88/88 under both isolation levels (eligibility, dates, all-or-nothing saves, concurrent saves, Start
    Delivery Run once, both switch settings across two companies, historical orders completing with the switch on,
    the correction paths for waiting plans);
  * final P28d loading-check test 78/78 under both isolation levels;
  * full suite: every vehicle-plan, dispatch, re-plan, release, driver-portal, payment, stock-reconciliation, godown
    and permission file passes.
* **Remaining uncertainty (pre-existing, not introduced by P35):**
  1. **Under REPEATABLE READ**, P28c's concurrent order-versus-correction case can over-reserve, and P28b's
     simultaneous return receipts can produce a 500. Production uses READ COMMITTED, where both pass. If the database's
     isolation level were ever changed, these become real risks. That is a P28b/P28c follow-up; P35 does not change it.
  2. **CA export rate-mismatch warning:** belongs to the undeployed GST package (P33 §8). It is not part of the deployed
     behaviour.
  3. **Test harness only:** the CA test's hard-wired port and the dashboard scan's comment match should be fixed in the
     tests themselves in a later maintenance package. Production code is unaffected.
