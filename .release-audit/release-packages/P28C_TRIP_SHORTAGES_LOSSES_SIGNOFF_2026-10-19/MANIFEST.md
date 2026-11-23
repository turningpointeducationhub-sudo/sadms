# P28c — Shortages, loss approval, damaged decisions, linked loss recovery, corrections, physical-stock sign-off

**Status: PACKAGED, NOT DEPLOYED, NOT APPROVED.** Prepared 2026-10-19 from the owner's decisions O1–O8, Q1–Q3 and design
points D-1 / D-2 (`design/DESIGN_P28c.md` revision 2; acceptance list `design/ACCEPTANCE_CHECKLIST.md`). Scope:
**sadms.shop only**; coupgrade.com and the CRM out of scope. Quantities only — no valuation (O3).

**Baseline (production today):** P28b backend (99 `src/` files, `backend/EXPECTED_PRODUCTION_SRC.sha256`) + M12 + P28b1
frontend (`index.html` 173bf5e7…). Step 1 compares all of it freshly and refuses on any difference.

**Environment:** tested locally on PHP **8.2.33** and 8.5.9 with MariaDB 11.8 (READ COMMITTED). Production was last observed
on PHP **8.2.34** (P28b preflight, 2026-10-18) — 8.2.33 is compatibility evidence, not an exact match. Step 1 prints the
server's current PHP version and requires 8.2.x.

| Layer | Change |
|---|---|
| Database | **M13** `migrations/2026_10_19_trip_shortages_losses_signoff.sql` (**a7bc7014…**; rollback in `M13_ROLLBACK.sha256`): six new tables (shortages, withdrawals, linked loss recoveries, damaged decisions, sign-off history, corrections log), `delivery_rejection_returns.shortage_id` + `correction_movement_id`, `vehicle_plans.stock_reconciled_at/by`, `RETURN_CORRECTION` appended to `stock_movements.type`, trigger `trg_drr_loss_needs_shortage` (a new write-off must be an approved loss of a declared shortage). Additive; no existing row changed; re-runnable; rollback SQL refuses once any P28c record exists. Ledger 31 → 32 |
| Backend | 1 new + 5 replaced (`backend/DEPLOY_FILES.sha256`, diffs in `backend/patches/`): `OrderService.php` (**d29e7e1a…**: order acceptance locks the ordered products' rows, in id order, before its existing availability check — D-2, see below), `TripReconciliationActionsService.php` (**b3e53ab9…**, new: declare / withdraw shortage, approve loss, damaged decision, linked recovery, correction, sign-off, reopen), `DeliveryReturnService.php` (**27f2cbb4…**: direct WRITTEN_OFF refused on both receipt routes, exact replays still answer; receipts refused on a signed-off trip), `TripStockReconciliationService.php` (**a784d3b3…**: Missing / Awaiting / damaged splits / loss ledger / sign-off state / legacy flag / commercial panel / action data), `TripStockReconciliationController.php` (**d72a5ea1…**: 8 endpoints; Excel wording = screen, new columns, History sheet), `routes.php` (**9cfeb476…**: 8 POST routes, Super Admin) |
| Frontend | build `index.html` **107f28e4…** (production configuration), 63 new assets, 0 clashes: Trip Stock Reconciliation actions and dialogs (form → review → explicit confirmation), new states and columns, legacy / signed-off banners, shortages and history panels, commercial status panel; order screen: Write Off option removed |
| Tools | 1 preflight · 2 backup · 3 M13 · 4 backend · 5 frontend · 6 server check (incl. HTTP with the package's bytes) · 7 recovery mode (P28b's, documented wider meaning) · 8 retire the staged P28b code rollback · 9 code rollback (only ALL_PAUSED + zero P28c records) · 9b M13 rollback |

## What changes for the office
* **No direct Write Off** (server and screen): Receive Rejected Return offers Restock and Damaged (held) only; goods not
  back are **declared as a shortage** (driver's explanation recorded by the admin, admin's own reason), then the loss is
  **approved** in a separate action (quantity review, its own reason, explicit confirmation; same Super Admin allowed).
  Historical write-offs stay as recorded and are labelled so.
* **Damaged goods:** Dispose and/or Return to saleable stock after inspection (splits allowed; inspection note for the
  stock part). Only the inspected part adds stock, once; disposal moves nothing.
* **Recovery after loss** (also after replacement goods went out, and for historical write-offs): a separate record
  linked to the loss — saleable part adds stock once, damaged part held for a decision; cumulative ≤ the loss; the loss,
  the order quantities and any replacement trip stay exactly as recorded.
* **Corrections** reverse one entry (never delete) with a reason; refused, with the reason and nothing changed, when the
  goods went out again or are allocated to a later trip, when reversing would use stock promised to open orders
  (`Stock::availableFor` under the product row lock), or when a later entry depends on it. No stock-adjustment advice.
* **Sign-off** = physical stock only ("not a financial settlement"); needs a completed trip with nothing awaiting,
  missing, damaged-undecided or inconsistent; **Reopen** with a reason; corrections and recovery need Reopen first.
  Legacy trips (completed before P28b) cannot be signed off; their existing pending-return lines can take shortage → loss.
* **Commercial vs physical:** Close Remaining and credit notes never clear a return obligation; shown in a separate panel.
* **Correction vs order acceptance (D-2) — fixed, not accepted as a risk.** Reproduced locally with separate connections
  and controlled timing in both orders (`evidence/race_correction_vs_order_BEFORE_fix.log`): from stock 10 / reserved 0,
  a stock-reducing correction and a 9 KG order both succeeded, leaving stock 2, reserved 9, available **−7**; the order was
  then approved and packed, and only dispatch refused it ("needs 9 … only 2 in stock"). So the requirement was violated
  at acceptance even though stock never went negative. Smallest fix: order acceptance takes the products' row lock (id
  order) before its availability check — the lock the correction already holds — so whichever commits second is refused
  at its own check (`evidence/race_correction_vs_order_AFTER_fix.log`: correction-first → order 409, stock 2 reserved 0;
  order-first → correction 409, stock 10 reserved 9). It also serialises two simultaneous orders for the last stock.
  No other order-entry change; order-entry precision stays a separate issue.

## Tests and evidence
| | Result | Evidence |
|---|---|---|
| `test_trip_p28c.php` (real HTTP, 4 workers, synthetic data) — sections A–K of the acceptance list: write-off removal incl. replay and DB trigger; shortage/loss incl. simultaneous approvals; damaged splits, replay, whole-unit rule, simultaneous decisions; linked recovery before and after replacement dispatch (allocations, replacement movement, order and plan quantities byte-identical), double tap, three simultaneous recoveries, historical write-off; corrections (availability guard, simultaneous corrections, redispatch / later-trip guard, decision and recovery dependencies, refusal changes nothing, no stock-adjustment advice); sign-off blockers, fingerprint, writes refused while signed off, reopen, sign-off racing a correction; commercial vs physical (closure, credit-note eligibility, money fingerprint, re-planning); worked example §14.1/14.2 stock path −10, −8, −7.40, −6.70 and −6.40; full pause matrix; legacy trips without backfill; Excel words / History sheet; balance E = R + G + W + M + Aw and the loss ledger on every line | **92/92** PHP 8.5.9 · **92/92** PHP 8.2.33 (P28b 129/129 and P28a trip test 54/54 on both) | `evidence/backend_P28c_tests.log` |
| Full backend suite (MariaDB 11.8, M12 + M13, PHP 8.5.9; isolated run, PHP-vs-DB clock offset ~1 ms) | **84 of 85 files, 2,007 assertions** — the only failure is `test_ca_sales_export.php`, whose bootstrap resets its DB on port 3306 only; run there it gives 45/46 with the known GST "rate mismatch" failure of the undeployed GST package, identical on P27/P28a/P28b (`evidence/ca_export_test_P28c_mysql3306.log`). Earlier intermittent P28b legacy-cancellation failures were traced to the P28b test fixture: `completed_at` is PHP time truncated to whole seconds while the test set go-live from the DB clock 5 ms later, so a Docker-VM clock lag of a few ms at the start of a second flipped "completed before go-live"; the fixture now waits for the next whole second around go-live (test-only change; no application change; 129/129 in every run since). Older suites updated for "no direct write-off" with their intent kept | `evidence/backend_suite_P28c.log`, `tests_not_deployed/backend/*.diff` |
| **Correction vs order acceptance race** (section L; separate DB connections, controlled timing) | before the fix, both interleavings: stock 10 → 2, reserved 9, available **−7** (order approved and packed; dispatch then refused). After the `OrderService` lock: correction-first → order refused (stock 2, reserved 0); order-first → correction refused (stock 10, reserved 9); two simultaneous orders for the last stock → one. PHP 8.5.9 and 8.2.33 | `evidence/race_correction_vs_order_BEFORE_fix.log`, `evidence/race_correction_vs_order_AFTER_fix.log` |
| Frontend | `tsc` clean; vitest **983/983** (87 files): 12 new P28c tests (quantity rule incl. exact remainder, correctable entries, every dialog's review/confirmation, banners); order-screen tests updated (no Write Off) | `evidence/frontend_vitest_P28c.log` |
| Build | production configuration; package build = tested candidate 107f28e4… | `evidence/frontend_build_*` |
| M13 | applied twice (re-runnable) and rolled back on two databases with the production-shaped ENUM (the P28b1 rehearsal clone and the P28b recovery-drill DB with real P28b records): schema after rollback byte-identical; a partial apply (stopped by an error during development) also rolled back to an identical schema | `evidence/m13_local_test.log` |
| **Rehearsal** (PHP 8.2.33; layout = deployed P28b src + P27/P28a/P28b/P28b1 public_html; DB = clone with real P28b records; staged copy owner-only) | out-of-order steps refused; preflight ALL PASS; verified backup; M13 twice; backend + frontend; server check ALL PASS (87 files 644, HTTP 200 with package bytes for / and 65 files, P28b control row and records unchanged); check FAILS on an unreadable file and a changed file; step 8 retire / restore / re-apply; smoke over HTTP (Write Off 422, declare 200, approve 200, sign-off blocked 409); pause drill (RECEIPTS_PAUSED: declare 200, recovery 409, sign-off 409; ALL_PAUSED: approve 409, read 200, Excel 200); with P28c records: code rollback, 9b and the M13 rollback SQL all REFUSED; no-records case: 9 → P28b + P28b1 back, 9b → schema identical to the pre-M13 backup, redeploy ALL PASS | `evidence/rehearsal_P28c.log`, `tests_not_deployed/local_tools/rehearse_P28c.sh` |
| Design previews (static, fictional) | 10 screens × desktop / phone | `design/design_previews/` |

## Evidence map for the owner's review points (2026-10-20)
| Point | Covered by (all passing) |
|---|---|
| Recovery after replacement dispatch without extra delivery entitlement | `test_trip_p28c.php` D5: replacement RETURN_REDISPATCH movement, reconsumption allocations, order lines and trip plan lines byte-identical before/after the recovery; the order's remaining / delivered quantity per line identical (no new entitlement); `after_redispatch` recorded; stock +1 only |
| Cumulative recovery limits, duplicate and concurrent requests | D3 (partial before/after re-plan; further recovery refused at net 0), D4 (double tap → one record, stock once; same key other content → 409; three simultaneous requests → Σ ≤ loss, stock = accepted saleable), D6 (historical write-off limits) |
| Commercial closure leaves the physical return obligation intact | G1 (Close Remaining 4 KG with 2 KG not back: still "Awaiting return", sign-off refused), G2 (credit-note eligibility unchanged by shortage + loss), G3 (approve loss changes no order, payment, credit note, invoice, outstanding or closure), G4 (re-planning refused while Missing) |
| Legacy shortage / loss without backfill | J1–J3 (legacy label, no expected-back row ever written, declare refused on never-attempted quantity, existing pending-return line: declare → approve → recover, still receivable, sign-off refused) |
| Correction and sign-off concurrency | E1 (two simultaneous corrections with 1 KG free → one), F4 (sign-off racing a correction → exactly one wins, never signed off with goods awaiting), L1/L2 (correction vs order acceptance, both orders), L4 (simultaneous orders), B7/C5 (simultaneous approvals / decisions) |

## Deployment (owner approval required)
Upload to `~/release_staging/`, then on the server, in order (stop on any failure):
1. `bash tools/1_preflight_readonly.sh` — ALL PASS.
2. `bash tools/2_backup_before_release.sh` → backup directory (verified).
3. `bash tools/3_apply_m13.sh <backup dir>` — values as printed under EXPECTED.
4. `bash tools/4_install_backend.sh` — new file first, routes.php last, mode 644.
5. `bash tools/5_install_frontend.sh` — assets first, index.html last, mode 644.
6. `bash tools/6_post_deploy_server_check.sh <backup dir>` — ALL PASS incl. readability and HTTP.
7. `bash tools/7_reconciliation_mode.sh status` only (expect ACTIVE / DISABLED).
8. `bash tools/8_retire_superseded_rollback_tools.sh` (dry run: exactly P28B tools/9_rollback.sh, problems 0) then `--apply`.
9. Owner look-only checks: `POST_DEPLOY_CHECKLIST.md`. Recovery: `RECOVERY.md`.

## A. Approval wording (owner)
> **I approve deployment of P28C_TRIP_SHORTAGES_LOSSES_SIGNOFF_2026-10-19 to sadms.shop on top of the deployed P28b backend and P28b1 frontend: migration M13 2026_10_19_trip_shortages_losses_signoff.sql (a7bc7014); the new TripReconciliationActionsService.php (b3e53ab9); the updated DeliveryReturnService.php (27f2cbb4), OrderService.php (d29e7e1a), TripStockReconciliationService.php (a784d3b3), TripStockReconciliationController.php (d72a5ea1) and routes.php (9cfeb476); and the frontend build index.html 107f28e4. This replaces direct Write Off with Declare Shortage → Approve Loss on server and screen (historical write-offs kept as recorded), adds damaged-goods decisions, linked recovery after loss, guarded corrections and the physical-stock sign-off with Reopen — quantities only, never a financial settlement — and makes order acceptance take the products' row lock before its availability check, so a correction can never remove stock an order is being promised. Step 1 must confirm, read-only and fresh, the deployed P28b/P28b1 state and the server's PHP 8.2.x version; step 2 must complete and verify the backup; M13 before the backend, backend before the frontend; every installed file mode 644 and step 6 must confirm readability and HTTP 200 with the package's bytes. Step 7 status only; in step 8 retire only the staged P28B tools/9_rollback.sh, preserving the original. I understand that once a P28c record exists, recovery is by recovery mode and fixing forward, not by rolling the code back. Stop on any failed check. Do not change coupgrade.com or the CRM.**
