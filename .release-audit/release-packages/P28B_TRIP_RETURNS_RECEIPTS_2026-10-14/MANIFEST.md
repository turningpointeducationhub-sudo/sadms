# P28b — Trip returns: expected returns at Complete Plan, physical receipt (saleable / damaged held), dispatched-order cancellation guard, recovery mode

**Status: PACKAGED, NOT DEPLOYED, NOT APPROVED.** The legacy-order blocker is **resolved** (2026-10-15): SO/2026-27/00318 was a
software test; the owner confirmed no goods left the godown and cancelled it in SADMS; read-only verification passed and
the legacy report now shows **A = 0, B = 0, C = 0** (`evidence/order_SO-2026-27-00318_POST_CANCELLATION_verification_2_PRODUCTION.log`).
No gate acknowledgement is needed. Deployment still needs the owner's P28b approval (§A). Prepared 2026-10-14 (revised the same day after the owner's review:
recovery mode, rollback guards, legacy exception made a separate decision). **Revised 2026-10-17:** owner rule for
fractional expected-back rows (§1 "Whole-unit rule", tests section P) — `DeliveryReturnService.php` 0a74b5a3 → 46c724a1,
`TripReceiptDialog.tsx`, build bb6df46c → 33272093; nothing else changed. Scope: **sadms.shop only.** coupgrade.com
and the CRM are out of scope. Design: `work/P28_trip_stock_reconciliation_design/DESIGN.md` §15 and §15.11; owner
decisions D1–D4 as confirmed. Recovery: `RECOVERY.md`. Policy exception for review: `LEGACY_CANCELLATION_EXCEPTION.md`.
Later phases: `PHASE_DEPENDENCIES.md`.

**Depends on P28a.** Built on the tested P28a candidate (`P28A_TRIP_RECONCILIATION_VIEW_2026-10-13`), **deployed
2026-10-15 06:26 UTC and accepted with the two known display defects fixed by this package** (Excel column widths; older
whole-order deliveries shown as not delivered on the trip view) — P28a `DEPLOYMENT_LOG.md`, "P28a acceptance". Its row 8a
(KG message, production KG = 2 decimals) is an observation only; the BAG/PCS live check (8b) was not performed. Installable only where P28a is
installed: step 1 compares live `src/` with the state **after P28a** (99 files) and `index.html` with P28a's
**40ab1939…**, and refuses on any difference. Deploy P28a first (its own approval, steps and checks), then P28b.

**Accurate label:** P28b **writes**. It adds migration M12, records new rows at Complete Plan, adds a receipt workflow
that changes stock, **changes cancellation behaviour** for vehicle-dispatched orders, and **refuses manual Out for
Delivery / Delivered** for an order whose vehicle trips are over. Invoices, payments, credit notes, refunds and sales
figures are not changed. The legacy cancellation exception stays **disabled** (owner decision 2026-10-14).

| Layer | Change |
|---|---|
| Database | **M12** `migrations/2026_10_13_trip_return_expectations.sql` (5dce5595…; rollback ab8d3a98…). New table `trip_return_expectations`; `delivery_rejection_returns` gains `trip_return_expectation_id`, `source_id` (NOT NULL, filled from the attempt line for every existing row), `receiving_godown_id`, `receipt_batch_id`, disposition `DAMAGED_RECEIVED`, checks `chk_drr_source_id` / `chk_drr_one_source`, unique key `uq_drr_idem_source` replacing `uq_drr_idempotency`, `delivery_event_item_id` NULL-able, trigger `trg_drr_source_id`; `vehicle_plans.trip_returns_recorded_at`; **control row** `trip_reconciliation_control` (go-live cut-off, recovery mode, legacy-exception switch — changed only by tools 4 and 7) and its change log `trip_reconciliation_control_log`. Ledger 30 → 31. No existing value changed except filling `source_id`. Re-runnable. |
| Backend | 9 replaced files, no new file (`backend/DEPLOY_FILES.sha256`, diffs vs P28a in `backend/patches/`): `src/Domain/DeliveryReturnService.php` (46c724a1…, one receipt core, recovery-mode control, whole-unit rule per source incl. expected-back rows), `src/Domain/DeliveryReconciliationService.php` (93faa7bc…, expected returns, pause message), `src/Domain/TripStockReconciliationService.php` (ca3a1af9…, trip read model; whole-order-delivery display rule), `src/Domain/VehiclePlanService.php` (084c0d04…, expectations at Complete Plan, re-plan rules, pause), `src/Domain/OrderService.php` (715f94fb…, cancellation guard, legacy exception (disabled), manual-status rule), `src/Http/Controllers/DeliveryReturnController.php` (69a1562b…), `src/Http/Controllers/OrderController.php` (3124b28b…, guard and manual-status rule on the order screen), `src/Http/Controllers/TripStockReconciliationController.php` (05c85791…, receipt endpoint, Excel columns, column widths), `src/routes.php` (41838f6e…, one POST route) |
| Frontend | 6 source files (`frontend/src_patches/`, new `TripReceiptDialog.tsx`) → build `index.html` **33272093…**, 63 new assets (`frontend/NEW_ASSETS.txt`), 0 clashes; source maps kept out of `dist/` |
| Tools | **0 legacy never-attempted report (read-only)** · 1 preflight · 2 backup · 3 M12 · 4 backend (+ records go-live) · 5 frontend · 6 server check · **7 recovery mode / legacy decision** · **8 retire superseded rollback tools** · 9 code rollback (no-records case only) · 9b M12 rollback |

**Baseline** = production after P28a, **as recorded in this package** (`backend/EXPECTED_PRODUCTION_SRC.sha256` = the
P28a package's expected state; P28a's own baseline is the P27 deployment evidence of 2026-10-13). **Recorded hashes, not
a fresh live comparison** — nothing in production was accessed. Step 1 performs the fresh comparison and refuses on any
difference. `public_html/index.php` must still be 52bb17d4… (P25).

**Environment:** last observed production PHP **8.2.34**. Local testing on PHP **8.2.33** (lint, the P28b test,
the rehearsal and the recovery drill) is **compatibility evidence, not an exact production-version match**; the full
suite ran on local PHP 8.5; MariaDB 11.8 (READ COMMITTED test container).

## 1. What changes

* **Complete Plan** records, for each order still out on the trip, the never-attempted quantity: planned − delivered −
  not accepted on **this** trip (`trip_return_expectations`, basis "planned quantity — loading not recorded"). Quantity
  on an attempt line keeps its existing return path and is never copied (no double count). No attempt is invented.
  Cancelled and delivered orders are skipped. A second completion records nothing.
* **Trip Stock Reconciliation → Record Receipt** (Super Admin): saleable and damaged per line (attempt lines and
  never-attempted lines), receiving godown (trip's by default), **Review** (stock effect, nothing saved) → **Verify &
  Approve**. Saleable → one `REJECTED_RETURN` movement; damaged → **"Damaged — held"**, no stock movement.
* **Order → Receive Rejected Return** (same contract): also lists never-attempted lines, offers **Damaged (held)**,
  records the receiving godown. One core for both: same pending limit per source line, whole-unit rule, idempotency key
  + fingerprint, lock order plan → orders → products, deadlock retry.
* **Whole-unit rule on receipts (P28a's rule; owner rule for expected-back rows 2026-10-17):** BAG/PCS whole numbers,
  KG at most the unit's decimals (production: 2). An entry finer than that is accepted **only** when (1) records of
  that **same** source already break the rule — its own recorded quantity (rejected quantity, or expected-back quantity
  written at Complete Plan) or an earlier active return of it is fractional, (2) this receipt resolves **exactly** the
  remaining pending quantity of that source (one entry, or saleable + damaged together, with at most one fractional
  entry), and (3) the pending limit holds (no over-receipt). Whole units first, then the exact fraction, is allowed.
  Another row's or order's fractional history never qualifies a clean row. Nothing is closed or written off to absorb a
  fraction. With one entry per source (the order-level route; every P28a case) the rule is P28a's, unchanged (P28a
  test section H re-passed). The trip receipt screen applies the same rule per row (`lineError`) — the server decides.
  Fractional order lines exist because order entry does not check unit precision: a **separate issue**, not changed
  here (`release-packages/ISSUE_ORDER_ENTRY_UNIT_PRECISION_2026-10-17.md`; 0 open such lines in production, 2026-10-17).
* **Damaged goods (D1 = a):** held outside saleable stock awaiting a decision (P28c). They count as resolved for the line.
* **Cancellation guard:** cancelling a DISPATCHED / OUT_FOR_DELIVERY order that went out on a vehicle trip is **refused**
  (receive on Trip Stock Reconciliation, then Close Remaining Quantity or Release). Orders dispatched without a vehicle
  plan: unchanged. P26's guards stay and still run.
* **Legacy cancellation exception — kept DISABLED (owner decision 2026-10-14).** The code and switch exist
  (`LEGACY_CANCELLATION_EXCEPTION.md`) but step 7 is not run. What remains for orders on trips completed before go-live
  is listed exactly in that document's §0: no cancel, no manual status; Release (goods go out again, no stock change) or
  Close (shortfall, **no restock**) from DISPATCHED; a receipt only for not-accepted quantity on an attempt line —
  **never-attempted pre-go-live goods have no receipt path**.
* **Re-planning (D2):** goods recorded as expected back must be received before re-planning; restocked never-attempted
  goods are deducted again when they go out on the next trip, once. Trips completed before P28b: unchanged (D4).
* **Manual Out for Delivery / Delivered — refused by the server** (`OrderService::tripStatusRefusal()`, checked in
  `transition()` under the order row lock) for an order that went out on at least one vehicle trip and is **not on a
  DISPATCHED trip now** — received back, closed, released and waiting, or completed before go-live. A direct API request
  or an old browser tab gets 409 and nothing changes (order, history, stock, retailer outstanding, targets, audit,
  notifications — tested). Found during this review: before the fix a direct request marked a closed, restocked order
  Delivered and raised the retailer's outstanding (`evidence/manual_status_direct_api_before_after.log`). The driver's
  screens run inside a DISPATCHED trip and are unaffected (delivery after redispatch tested); orders never put on a
  vehicle trip keep the generic buttons. The screen shows the same rule.
* **Release Remaining / Close Remaining** therefore start directly from DISPATCHED for every order whose vehicle trips
  are over (attempted, recorded as expected back, or pre-go-live) and record the status step themselves ("Office closing
  remaining quantity: the trip delivered nothing of this order") — the only internal path past the rule above.
* **Recovery mode** (`RECOVERY.md`, tool 7): pause receipts, or all P28b writes, while reads, labels, the cancellation
  guard and the duplicate-receipt protections keep working; the screens show the pause message.
* **Trip view / Excel / print:** "Not attempted" shows the recorded quantity ("recorded at completion"); columns Damaged
  (held) and Expected Back.
* **Two display fixes found in P28a's post-deployment checks (2026-10-15), formatting / display only:**
  * **Excel column widths:** column A was ~175 characters wide on all four sheets (auto-size measured the title and
    note lines). Widths now come from the table (header + rows); every cell value and number format is byte-identical
    (`evidence/excel_column_width_fix_before_after.log`; test: trip reconciliation G width check).
  * **Older whole-order deliveries on the trip view:** an order marked Delivered through the older whole-order route
    (no per-line delivery record) showed 0 delivered and "not attempted" on the trip, while its order card shows it
    delivered. The trip view now applies the order card's display rule (on the trip carrying its DELIVERED event, or its
    only dispatched trip); nothing is written, no stock or return figure changes. Production has 3 such orders, all on
    still-dispatched trips (`evidence/postdeploy_check5_*.txt`; test section W, which fails without the fix).
* **Unchanged:** invoices, payments, credit notes, refunds, P24 dashboard/sales rules, P25 auth/retailer, P27 exports,
  driver screens, roles.

### UI path for a never-attempted order (no manual "Out for Delivery")
1. **Vehicle Plans → plan → Complete Plan** (acknowledge the unresolved orders, notes) — the order stays DISPATCHED; its
   goods appear on Trip Stock Reconciliation as "Never attempted — recorded at trip completion".
2. **Trip Stock Reconciliation → Record Receipt** — count saleable / damaged, Review, Verify & Approve.
3. **Orders → the order → Delivery Reconciliation** — **Close Remaining Quantity** (the order will not be delivered;
   credit note as usual) **or Release Remaining for Re-planning** (add it to the next trip; its goods are deducted again
   when that trip is dispatched). Both start from DISPATCHED and record the status step themselves. Neither the screen
   nor the API allows "Out for Delivery", "Delivered" or "Cancel" — before and after Close / Release — while the order
   is not out on a dispatched trip; delivery happens on a later trip through the driver screens.
Screenshots `14…17b` (preview) and test section U.

### Go-live boundary (no backfill, D4)
| At go-live | Behaviour |
|---|---|
| Plan already COMPLETED | no expectation rows; attempt-linked pending returns receivable as before; unattempted quantity stays a calculation |
| Plan DISPATCHED | when completed after go-live, expectations are written from its state at that moment |
| Older unattempted order (exception disabled) | no cancel, no manual status; Release (no stock change) or Close (shortfall, no restock) from DISPATCHED; no receipt path for never-attempted goods — `LEGACY_CANCELLATION_EXCEPTION.md` §0 |

## 2. Tests

| | Result | Evidence |
|---|---|---|
| `test_trip_returns_p28b.php` (real HTTP, synthetic data, 4 PHP workers): A–H as before (completion once / no double count; receipts, damaged held, limits, retry; attempt lines; re-plan; cancellation guard; access; **G0 forced interleavings** and **G1–G5 genuinely concurrent requests**: completion vs delivery, receipt vs cancellation, three simultaneous receipts, double tap, same products); **R recovery mode**: both receipt routes refused with nothing written, replay of a pre-pause receipt still 200, reads/labels/Excel intact, guard intact, ALL_PAUSED stops Complete Plan and Release-by-expectation, resume records once, **pause barrier** (a pause waits for a receipt in flight: lock wait, the receipt commits, later receipts refused); **L legacy exception**: disabled by default, restore lines, reason required, confirmation required, audited, once, **two simultaneous cancels → one**, no go-live / completed after go-live → refused, client flag cannot unlock a P28b trip, newer plan (planned / dispatched) → refused, closure / payment → refused, ALL_PAUSED → refused; **U UI path**: no Out for Delivery / Cancel offered after completion, receipt, Close from DISPATCHED with accurate history remark, no manual Delivered after Close or Release, re-dispatch deducts once; **W older whole-order delivery** on the same trip as a never-attempted order and a per-line partial order: the delivered order is shown delivered like on its order card and gets **zero** expected-back at Complete Plan, the never-attempted order gets exactly its planned quantity (RICE 3 KG, ATTA 1 BAG), the partial order none — 2 expected-back rows on the trip in total; **S manual status (server)**: received back → Out for Delivery, closed → Delivered, released → Delivered, re-planned-not-dispatched → Delivered: each 409 with an unchanged fingerprint of orders, history, stock movements, product stock, retailer outstanding, targets, audit and notifications; after redispatch the driver delivers normally (outstanding +400 once); pre-go-live trip: manual Out for Delivery refused, Release from DISPATCHED; no-vehicle orders unchanged | **109/109** (with W) — PHP 8.5 and PHP 8.2.33; **129/129 with section P** (2026-10-17) | `evidence/php82_lint_and_p28b_test.log`, `evidence/precision_rule_P28b_2026-10-17.log` |
| **Section P — precision rule (2026-10-17)**, KG configured to 2 decimals, fractional order lines 2.5 BAG / 1.125 KG next to clean lines of the same products on the same trip | P1 fractional expected-back rows recorded as planned, trip view KG = 2; **P2** non-exact invalid fractions refused (0.5, 1.5, 0+1.5, 0.5+0.5, 0.7+1.8 two fractional boxes; 0.125 and 1+0.115 KG), nothing written; **P3** 2 BAG then exact 0.5 BAG (damaged, held), 1 KG then exact 0.125 KG, stock credited once; **P4** over-receipts refused (3 BAG, 2.5+0.5, 1.13 KG, anything on a resolved row); clean rows refused 0.5 / 1+0.5 / 1.5+0.5 / 0.125 / 2.875+0.125 on the trip **and** order routes although the same product has fractional history on the other order; **P5** split with the fraction in the damaged box (stock +1 only) and in the saleable box (+0.375 only); same-key retry replays with no new record or stock; same split under a new key refused; 0.7+0.8 and 0.5+0.5 refused; **three simultaneous receipts** of one 1.5 BAG row → exactly one, 1.5 recorded once, stock = winner's saleable part only; **double tap** of an exact 1.375 KG remainder → recorded once, +1.375 once; no closure, 0 WRITTEN_OFF, no damaged record with a stock movement; **P6** legacy fractional delivery line: 0.5 alone refused (order route), 0.5+0.5 refused, 1 + 0.5 damaged accepted | **20/20** — PHP 8.5.9 and PHP 8.2.33 | `evidence/precision_rule_P28b_2026-10-17.log` |
| P28a delivery-line rule after the change (`test_trip_stock_reconciliation.php`, incl. section H: 0.5 refused on a legacy 1.5 BAG line, 1 then exact 0.5 accepted, clean line refuses any fraction) | **54/54** — PHP 8.5.9 and PHP 8.2.33 | `evidence/precision_rule_P28b_2026-10-17.log` |
| **Full backend suite after the precision rule (2026-10-17)** (MariaDB 11.8, M12, PHP 8.5.9) | **83 of 84 files, 1,913 assertions**; the only failure is `test_ca_sales_export.php` (its bootstrap resets only the port-3306 database — environment, as in every earlier run). Every suite using the receipt core passed: P28b 129/129, trip reconciliation 54/54, delivery reconciliation 34/34, close remaining 24/24, return write path 18/18, dispatch race 1/1, handover safeguards 112/112, stock-delivery remediation 37/37, P5 12/12, P6 7/7, re-plan suites, acceptance 7/7 | `evidence/backend_suite_P28b_precision_rule.log` |
| Full backend suite (MariaDB, M12 applied), after the manual-status fix | 82 of 84 files, 1,882 assertions: `test_ca_sales_export.php` (port 3306 environment, as on P27/P28a) and `test_stock_delivery_remediation.php`, whose two L-02 assertions still encoded the old pre-go-live rule (no Close/Release from DISPATCHED). That test now asserts the new rule (manual Out for Delivery refused, Close from DISPATCHED, no stock change) and passes **37/37** with the P28b test **101/101** in the follow-up run. Earlier clean run before this fix: 83 of 84, 1,875. Interim runs: `work/…/evidence_history/` | `evidence/backend_suite_P28b_mariadb.log`, `evidence/backend_suite_P28b_followup.log` |
| Legacy gate in tools 1 and 6 (fictional A = 1) | stops without acknowledgement and with a wrong number; passes only with `LEGACY_OPEN_ACKNOWLEDGED=1`; rehearsal on the synthetic clone: A = 0, PASS | `evidence/legacy_gate_check.log`, `evidence/rehearsal_P28b.log` |
| Legacy never-attempted report (tool 0), fictional data only | P28b preview (M12): A = 1 order (the pre-go-live stand-in trip), B = C = 0; P28a preview (no M12, production's shape): A = 1 order, 2 lines; read-only transaction, no names | `evidence/legacy_report_on_fictional_data.log` |
| Direct API status requests on fictional preview data (old browser tab) | before the fix: all four accepted, a closed order marked Delivered (+₹200 outstanding); after: all four 409, records unchanged | `evidence/manual_status_direct_api_before_after.log` |
| Affected suites after the two display fixes (2026-10-15) | trip reconciliation 54/54, P28b 105/105 (incl. W; 109/109 after W was extended 2026-10-16), delivery reconciliation 34/34, vehicle-plan summary Excel 14/14; PHP 8.2.33: lint 9/9, P28b 105/105 twice | `evidence/php82_lint_and_p28b_test.log` |
| `test_ca_sales_export.php` on port 3306 | 45 passed, 1 failed — the known GST "rate mismatch" failure of the undeployed GST package, same on P27 and P28a | `evidence/ca_export_test_P28b_mysql3306.log` |
| Migration M12 (incl. control tables) | applied twice (idempotent), trigger fills `source_id`, rollback refuses with P28b records, rollback restores the exact pre-M12 schema and removes the control tables | `evidence/migration_M12_local_test.log`, `evidence/rehearsal_P28b.log` |
| P28a code with P28b records (why a code rollback is unsafe) | damaged → "Written off", never-attempted receipts drop out of trip totals, pending expectations invisible, guard gone | `evidence/rollback_P28a_code_with_P28b_records.log` |
| Frontend after the precision rule (2026-10-17) | `tsc` clean; full vitest **967/967** (86 files); `TripReceiptDialog.test.tsx` 9/9 incl. 5 new: fractional BAG / KG-2 rows (exact remainder in either box, whole first then fraction), non-exact and two-fractional-box refusals, over-receipt, clean rows never excepted, in-dialog clean vs fractional row of the same product | `evidence/frontend_vitest_precision_rule.log` |
| Frontend (2026-10-14) | `tsc` clean; full vitest **962/962** (new since the first P28b round: recovery-mode messages on the trip and order screens; the legacy dialog with restore list, reason and counted-goods box) | `evidence/frontend_tsc_P28b.log`, `evidence/frontend_vitest_P28b.log` |
| Build | `VITE_API_URL=https://sadms.shop/api/v1`; package build = tested candidate **33272093…** (2026-10-17; previously bb6df46c…) | `evidence/frontend_build_*` |
| Deployment rehearsal (**re-run 2026-10-17 on the rebuilt package — DeliveryReturnService 46c724a1, index.html 33272093: same PASS / FAIL / REFUSED sequence as 2026-10-14**; PHP 8.2.33; layout = P27 state + P22_P23…P27 staged as on the server + P28a; clone of synthetic sim_prod) | P28b refused on P27; P28a installed with its own tools; P28b preflight ALL PASS; out-of-order steps refused; M12 (re-run safe) → backend (go-live recorded) → frontend → server check ALL PASS; tamper → FAIL; tool 7 needs a reason; **P28a rollback refused on P28b**; with a P28b record: 9 refused unpaused, refused paused, old override refused, 9b refused; no-records case: pause-all → 9 → control reset → 9b → schema **identical**, all P28b tables/trigger gone; redeploy records a fresh go-live, ALL PASS; **step 8** with P22_P23…P27 staged as on the server: dry run lists exactly P22_P23, P26, P28A (problems 0); apply retires those three — the only changes in staging are the three renames (bytes unchanged) and three notes; P24/P25/P27 untouched; archive copies + RETIRED.sha256; `--restore` → staging **identical** to before; a changed listed script → apply refused, nothing changed | `evidence/rehearsal_P28b.log`, `tests_not_deployed/local_tools/rehearse_P28b.sh` |
| **Recovery drill** (not re-run 2026-10-17: the precision change touches only receipt validation, not recovery-mode code; recovery section R re-passed in the 129/129 runs on PHP 8.5.9 and 8.2.33; PHP 8.2.33; deployed P28b layout; copy of the fictional preview DB with real P28b records; run before the manual-status fix, which does not touch recovery-mode code — section R re-passed after it) | pause-receipts: both receipt routes 409, database fingerprint unchanged (returns, movements, stock, expectations, history); trip view / order cards / Excel 200 with damaged-held, expected-back and pause message; cancel refused (client confirmation ignored); pause-all: Release-by-expectation and legacy cancel refused; all three rollback tools refused with records present; resume: receipt records once (+1 KG), same key replays; legacy exception (enabled for the drill only): counted confirmation + reason → cancelled once, 1 audit entry, 1 RETURN movement, second attempt refused; every change in the control log | `evidence/recovery_drill_P28b.log`, `tests_not_deployed/local_tools/rehearse_recovery_P28b.sh` |
| P28a package re-rehearsed with the guarded rollback | ALL PASS (P27 → P28a → rollback → redeploy) | P28a package `evidence/rehearsal_P28a.log` |
| Working local preview (real API + build, fictional data; launcher hardened 2026-10-14 — its API no longer stopped by the test runner, watchdog restart; demo trip VP/2026-27/00004 = 10 planned → 5 delivered → 4 restocked → 1 pending; Products 4 / Retailers 8 / Sales Executives 1 listed) | trip view, Record Receipt (count, whole-unit refusal, review, approve), legacy exception disabled / enabled dialog, recovery-mode screens, UI path Complete Plan → Record Receipt → Close / Release, desktop and phone | `tests_not_deployed/preview/screenshots/` |

## 3. Deployment (owner approval required; P28a deployed and checked first)

**Readiness condition (pre-go-live policy):** before approval, run the read-only legacy report with the owner's
authorisation and record its result — `LEGACY_CANCELLATION_EXCEPTION.md` §6. **A = 0**: ready. **A > 0**: ready only if
every listed order is to be re-delivered (Release); goods that are back and will not go out need the proposed
"legacy counted return" (not built) before go-live.

**Production result (step 0, run 2026-10-14 12:56 UTC with the owner's authorisation, read-only,
`evidence/legacy_report_PRODUCTION_2026-10-14.log`):** A = 1 order — SO/2026-27/00318 on trip VP/2026-27/00008
(completed 2026-09-10), still DISPATCHED, 2 lines never attempted: ATTA 1 KG and UDID DAL SAFED 1 KG; B = 0; C = 0;
manual stock adjustments / returns without an order on those products since its dispatch: 0; separately, 2 attempt
lines still pending return (these have a receipt path).
**Resolution (2026-10-15):** owner confirmed SO/2026-27/00318 was a software test and neither item (Atta, one 5 KG bag;
Udid Dal Safed, 1 KG) left the godown. The owner cancelled it with the existing Super Admin Cancel action at 06:19 UTC,
reason "Software test order only. No physical goods left the godown and no sale or delivery occurred. Cancelled to
reverse the recorded dispatch stock deductions of 10 September 2026." Verified read-only: status Cancelled with that
reason in the history and one audit entry; exactly one reversal each (RETURN +1 BAG Atta → 1865, RETURN +1 KG Udid Dal →
2672); no payment, credit note, refund, delivery, return or closure; invoice INV/2026-27/00243 and CA batch 6 unchanged
(the order page keeps showing ₹338 unpaid on the cancelled order — accepted by the owner; excluded from active
receivables and future CA exports). Legacy report re-run: **A = 0, B = 0, C = 0** (2 attempt lines pending return remain
receivable as before). CA batch 6 share/import status is unknown; a correction notice is drafted only, not sent
(`work/P28b_trip_returns_receipts/package_docs_drafts_CA_notice_SO-00318.md`).

Upload this folder to `~/release_staging/`, then on the server, in this order:

0. **(authorised separately, read-only)** `bash tools/0_legacy_unattempted_report_readonly.sh --detail` — record the A / B / C counts.

1. `bash tools/1_preflight_readonly.sh` — all PASS, including **open legacy never-attempted orders: 0** (or `LEGACY_OPEN_ACKNOWLEDGED=<A>` per the owner's recorded decision). INFO: plans DISPATCHED (will get expectations when completed), COMPLETED (no backfill), and how many orders the legacy exception could ever apply to.
2. `bash tools/2_backup_before_release.sh` → note the backup directory.
3. `bash tools/3_apply_m12.sh` — table 1 · columns 5 · key 4 · trigger 1 · records filled · control row (no go-live, ACTIVE, DISABLED) · ledger 31. P28a code keeps working on it.
4. `bash tools/4_install_backend.sh` — refuses without M12; services, controllers, `routes.php` last; then **records the go-live** (UTC).
5. `bash tools/5_install_frontend.sh` — assets first, `index.html` last.
6. `bash tools/6_post_deploy_server_check.sh <backup dir>` — all PASS (incl. go-live recorded, writes ACTIVE, and the legacy report again — catches a trip completed during the deployment window). INFO: the exception state and how many superseded rollback tools step 8 will retire.
7. **Not run** — the legacy cancellation exception stays DISABLED (owner decision 2026-10-14). `bash tools/7_reconciliation_mode.sh status` only, to confirm.
8. `bash tools/8_retire_superseded_rollback_tools.sh` (dry run) — it must list exactly the scripts below as WOULD RETIRE (or NOT STAGED) and report `problems: 0`; then `--apply`. Exact list (`tools/8_RETIRE_LIST.txt`, with each script's sha256 as uploaded):
   * `~/release_staging/P22_P23_COMBINED_RELEASE_2026-10-08/tools/9_rollback.sh` — sha256 `b477a72409b63e86…` — would restore routes.php
   * `~/release_staging/P26_STOCK_DELIVERY_G2_S5_L02_2026-10-12/tools/9_rollback.sh` — sha256 `fecc46d798610184…` — would restore DeliveryReconciliationService.php, DeliveryReturnService.php, OrderService.php, VehiclePlanService.php
   * `~/release_staging/P28A_TRIP_RECONCILIATION_VIEW_2026-10-13/tools/9_rollback.sh` — sha256 `eda2d6c1bfae2e89…` — would restore DeliveryReconciliationService.php, DeliveryReturnService.php, TripStockReconciliationService.php, VehiclePlanService.php, TripStockReconciliationController.php, routes.php
   Not touched: P24, P25 and P27 rollback scripts (they restore none of P28b's files), every other file of every package
   (DEPLOYMENT_LOG, SHA256SUMS, evidence), `~/sadms_release_backups`, `~/domains`, other sites. Each retired script is
   renamed in place to `9_rollback.sh.retired_by_P28B` (bytes unchanged, verified), copied to
   `~/release_staging/_P28B_retired_rollback_tools/` with `RETIRED.sha256`, and a `RETIRED_BY_P28B.txt` note is left beside
   it; `--restore` puts every original back byte-for-byte (rehearsed). A listed script with different content, an unlisted
   staged script that would overwrite a P28b file, or a symbolic link makes `--apply` refuse with nothing changed.
9. Owner checks: `POST_DEPLOY_CHECKLIST.md` (look only).

**File modes (lesson from the P28a deployment, 2026-10-15):** the staged package is extracted owner-only on the server;
steps 4 and 5 now set every installed file to mode 644 explicitly before the atomic rename, and step 6 FAILS if any
installed file is not readable by the web server (rehearsed: staged copy owner-only → all installed files 644; index.html
set to 600 → step 6 FAIL). P28a itself had ~45 s of homepage 403 for this reason (see its DEPLOYMENT_LOG.md).

Between steps 4 and 5 the old P28a screens talk to the new backend safely (refused cancels are hidden or refused).

## 4. Recovery and rollback

* **If anything looks wrong after go-live: recovery mode, not rollback.** `RECOVERY.md`: `tools/7 pause-receipts` or
  `pause-all`, investigate with the read screens, fix forward from the P28b state, `resume`. Rehearsed on real P28b
  records (drill above).
* **Code rollback** `tools/9_rollback.sh <backup dir>` — **only** with writes `ALL_PAUSED` (tool 7) **and zero P28b
  records** (counted after the pause barrier). Refuses otherwise; **no override** (the earlier override is removed).
  Restores the exact P28a files, resets the control row (a redeploy records a fresh go-live).
* **Schema rollback** `tools/9b_rollback_m12.sh` — only after 9; the SQL refuses if any P28b record exists; restores the
  pre-M12 schema exactly (rehearsed: identical dump) and removes the control tables.
* **Earlier tools cannot bypass this:** P28a's rollback now refuses unless live = P28a and M12 is absent; P22_P23's and
  P26's rollback scripts check only their backups, so step 8 retires them (and P28a's) on the server. Copying files by hand from an
  old backup is not guarded by any tool (tool 6 of the latest package detects it).
* The 63 new assets stay on disk after any rollback (permanent Vite rule).

## 5. Remaining limitations (P28c / P28d — not in this package)

Order entry does not check unit precision — separate issue, not in this package
(`release-packages/ISSUE_ORDER_ENTRY_UNIT_PRECISION_2026-10-17.md`). No decision on damaged goods and no corrections (P28c); no shortage / missing classification or driver explanation
(P28c, D3); no trip sign-off (P28c); loading not recorded — every quantity is the trip plan (P28d).

## A. Approval wording (owner)

P28a's approval was given on 2026-10-15 (exact wording below, for the record); P28a is deployed and accepted with the two
known display defects fixed by this package. P28b's approval (revised 2026-10-17; replaces the 2026-10-14 wording, which named
DeliveryReturnService 0a74b5a3 and index.html bb6df46c):

> **I approve deployment of P28A_TRIP_RECONCILIATION_VIEW_2026-10-13 to sadms.shop: the two new backend files TripStockReconciliationService.php (3e6e69f0) and TripStockReconciliationController.php (2f09a888), the updated DeliveryReconciliationService.php (8d46de20), DeliveryReturnService.php (aca17245), VehiclePlanService.php (1ec93840) and routes.php (05dbecc6), and the frontend build index.html 40ab1939. This adds the read-only Trip Stock Reconciliation view and report, and the whole-unit rule on Receive Rejected Return. No migration. Backup first, backend before frontend, follow the package steps in order, stop and roll back on any failed check. Do not change coupgrade.com.**

> **I approve deployment of P28B_TRIP_RETURNS_RECEIPTS_2026-10-14 to sadms.shop. P28A_TRIP_RECONCILIATION_VIEW_2026-10-13 is deployed and accepted with the two known display defects fixed by this package (Excel column widths; older whole-order deliveries shown as not delivered on the trip view). Deploy: migration M12 2026_10_13_trip_return_expectations.sql (5dce5595); the updated DeliveryReturnService.php (46c724a1), DeliveryReconciliationService.php (93faa7bc), TripStockReconciliationService.php (ca3a1af9), VehiclePlanService.php (084c0d04), OrderService.php (715f94fb), DeliveryReturnController.php (69a1562b), OrderController.php (3124b28b), TripStockReconciliationController.php (05c85791), routes.php (41838f6e); and the frontend build index.html 33272093. This records never-attempted goods at Complete Plan, adds Record Receipt with damaged goods held outside stock, refuses cancellation of vehicle-dispatched orders, refuses manual Out for Delivery / Delivered for orders whose vehicle trips are over, and adds recovery mode. Whole-unit rule: P28a's rule for delivery lines is unchanged; for expected-back rows a quantity finer than the unit allows is accepted only when that same row's recorded quantity or an earlier return on that row is fractional, the receipt resolves exactly the row's remaining pending quantity (at most one fractional entry), and the total never exceeds that remainder; another row's history never qualifies a clean row, and nothing is closed or written off to absorb a fraction. Order-entry precision is a separate issue and is not changed. Step 1 must confirm, read-only and fresh, that production matches the recorded P28a state. Step 2 must complete and verify the backup (BACKUP_SHA256SUMS) before any change. Every installed file is set to mode 644, and step 6 must confirm all are readable by the web server. The legacy report must show A = 0 at both gates, step 1 and step 6; if not, stop — LEGACY_OPEN_ACKNOWLEDGED must not be set and no acknowledgement may be used. The legacy cancellation exception stays disabled: do not run step 7 (status check only). In step 8 retire only the staged rollback scripts listed in the MANIFEST (P22_P23, P26, P28A tools/9_rollback.sh), preserving their originals; touch nothing else. I understand that once P28b records exist, recovery is by recovery mode (RECEIPTS_PAUSED / ALL_PAUSED) and fixing forward, not by rolling the code back; the rollback tools refuse while P28b records exist. Backup first, M12 before the backend, backend before the frontend, follow the package steps in order, stop on any failed check. Do not change coupgrade.com.**
