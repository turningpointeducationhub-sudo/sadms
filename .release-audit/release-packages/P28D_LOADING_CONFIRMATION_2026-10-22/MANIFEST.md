# P28d — Loading confirmation before dispatch (+ server-tool-only emergency bypass)

**Status: PACKAGED, NOT DEPLOYED, NOT APPROVED.** Prepared 2026-10-22 under the owner's local-only authorisation and
decisions of 2026-10-22 (design `design/DESIGN_P28d.md` §13–§15). coupgrade.com and the CRM are out of scope.
Baseline: the deployed P28c (`P28C_TRIP_SHORTAGES_LOSSES_SIGNOFF_2026-10-19`, deployed 2026-10-20): `src/` = 100 files
(`backend/EXPECTED_PRODUCTION_SRC.sha256`), M12 + M13 (ledger 32), frontend **P28c 107f28e4 or P28c1 1fa2c789**
(both accepted; P28c1 recommended first). Step 1 compares everything freshly and refuses on any difference.

| Layer | Change |
|---|---|
| Migration **M14** `2026_10_22_trip_loading_confirmation.sql` (sha256 in `migrations/M14.sha256`) | additive: `vehicle_plan_loading_checks`, `vehicle_plan_loading_check_lines`, `loading_gate_bypass_windows`; 6 columns on `vehicle_plans` (content_version, loading_evidence, dispatch_loading_check_id, dispatch_bypass_window_id, dispatch idempotency key + fingerprint); `trip_reconciliation_control.loading_gate_go_live_at`; `quantity_basis` + LOADED_CONFIRMED; **two database-level gate triggers** `trg_vp_loading_gate` (vehicle_plans) and `trg_orders_loading_gate` (orders), inactive while the gate is off. **No existing row changed** (verified inside the migration). Rollback SQL refuses once any P28d record exists and drops the triggers |
| Backend (8 files) | new `TripLoadingService.php`, `TripLoadingController.php`; changed `VehiclePlanService.php`, `OrderService.php`, `TripStockReconciliationService.php`, `TripStockReconciliationController.php`, `VehiclePlanController.php`, `routes.php` (last). Hashes: `backend/DEPLOY_FILES.sha256`; patches: `backend/patches/` |
| Frontend | build `index.html` **a8335be9…**, 81 files, 63 new assets, 0 clashes; contains the P28c1 changes too (receipt-dialog wording, product name shown once). Patches: `frontend/src_patches/` |
| Tools | 1 preflight (lists PLANNED plans) · 2 backup · 3 M14 · 4 gate ON (database-enforced) then backend, then waits for the new code · 5 frontend · 6 server check · **7 emergency bypass (server only)** · 8 retire P28c's code rollback · 9 code rollback · 9b M14 rollback |

## What changes for the office
* **Confirm Loaded Quantities** (Super Admin, plan PLANNED): count every planned line. All equal → **Matched (LC-n)**;
  anything less → **Short (LC-n)**, kept in history, dispatch blocked; more than planned or a fraction of a whole unit is
  refused. A check never changes stock, orders, order items, invoices, payments or reservations.
* **Dispatch Vehicle** needs the plan's current Matched check. The server re-validates it inside the dispatch transaction
  after the plan row and every member order row are locked: still the active check, same plan version, same
  quantity fingerprint (vehicle, godown, every line's planned / ordered / exact remaining quantity), no member order
  cancelled. The dispatch review shows the check, who confirmed it, when and how long ago (no automatic expiry).
* **Invalidation**: Reopen to Draft, plan edit, add/remove order and plan cancel supersede the check at once (logged
  reason); a member order cancelled afterwards (office or field) or any quantity change makes it "out of date — recheck
  required" on the next read and refused at dispatch. A recount replaces the check; earlier checks stay in history.
* **Repeated / concurrent dispatch**: the same request resent → the original answer, nothing executed again; any other
  second request → 409 "already dispatched … nothing was done again". One SALE (or RETURN_REDISPATCH) and one invoice.
* **Every entry point**: an older browser tab (no check sent) → 409 "Confirm loaded quantities first … reload"; the generic
  order-status Dispatched for an order on a DRAFT/PLANNED plan → 409 "Dispatch it with that plan". Orders on no vehicle
  plan keep the generic button.
* **Trip view / print / Excel**: "Loaded: confirmed LC-n by … — every line as planned"; "Loading not verified — emergency
  bypass"; or "Loading not recorded (dispatched before loading confirmation started)". Expected returns of a confirmed
  trip carry basis LOADED_CONFIRMED (same quantities).
* Unchanged: receipts, shortages, loss approval, damaged decisions, recovery, corrections, sign-off / Reopen, cancellation
  guard and legacy exception (DISABLED), order-creation stock lock, reservations, credit notes, payments, CA export, Vehicle
  Plan Summary.

## Activation safeguard (owner review 2026-10-22)
The loading gate is enforced **by the database**, not only by the new PHP code. Step 4 switches the gate on **first**, then
swaps the files. From that moment the M14 triggers refuse (a) any UPDATE that moves a vehicle plan to DISPATCHED unless the
same statement records a current Matched loading check of that plan and version, or an emergency-bypass window in force,
and (b) any UPDATE that moves an order on a DRAFT/PLANNED vehicle plan to DISPATCHED unless it is inside that plan's own
dispatch (`@sadms_p28d_dispatching_plan`, set and cleared by VehiclePlanService for its own transaction). P28c code never
writes that evidence, so a web worker still running cached P28c code, or a dispatch request already in flight when the gate
goes on, is refused when it reaches its writes and its whole dispatch (stock, invoice, history) rolls back. Fail-closed:
while the files are being swapped, plan dispatch is refused; everything else works. The HTTP check in step 4 (new route
answers 401) therefore only confirms that the new code is being served — it is **not** what protects dispatch.
Evidence: suite section J (P28c code against the P28d database: J1 plan dispatch, J2 generic Dispatched refused, J3 order on
no plan still allowed, J4 P28c dispatch in flight when the gate goes on refused and rolled back, J5 P28d dispatch past its
decision when the gate goes on refused 409 and rolled back, J6 new path still works) and the rehearsal's second web server
running the backed-up P28c code after go-live (500, plan PLANNED, order PACKED, no SALE, no invoice).

## Plans that exist at go-live (owner decision 1)
Go-live = the moment step 4 records `loading_gate_go_live_at` (before the files are swapped).
* DRAFT / PLANNED → need a real loading check before dispatch. Step 1 and the backup list the PLANNED plans. **Do not
  dispatch any plan only to avoid the new requirement.**
* DISPATCHED (vehicle out) / COMPLETED / signed off → no check required or created; shown "Loading not recorded
  (dispatched before loading confirmation started)"; delivery, Complete Plan, returns unchanged (basis "planned").
* There is no window in which a plan can be dispatched without a check after go-live (database-enforced, see above).
  A dispatch that completed before the gate went on keeps `loading_evidence` NULL and reads "Loading not recorded".

## Emergency bypass (owner decision 3) — `tools/7_loading_bypass.sh`, exact rules in `design/DESIGN_P28d.md` §15
Off by default; never enabled by the deployment (step 4/6 verify 0 windows). Enabling needs explicit owner authorisation,
reason, reference and a bounded expiry (≤ 24 h, also enforced by the database); it lapses by itself. Activation, expiry /
deactivation and every dispatch that uses it are logged. It lifts only the loading-check requirement, only when chosen
explicitly, never over a counted shortage; the trip says "Loading not verified — emergency bypass".

## Tests and evidence (fictional data, isolated local databases; Docker Desktop restarted, never reset; one suite per DB)
| | Result | Evidence |
|---|---|---|
| P28d backend suite `test_trip_p28d.php` (real HTTP, 4 workers) | **78/78** on PHP 8.5.9 (READ COMMITTED **and** REPEATABLE READ) and **78/78** on PHP 8.2.33. Sections: A before go-live = P28c; B checks (short/matched/replay/validation/roles/company) write nothing else; B2/C1 the two "no current check" wordings (never checked vs. earlier checks superseded by a reopen); C plan change, exact-check dispatch, same-key replay, second-tab 409; D cancel/quantity change → not applicable; E generic endpoint; **F controlled-timing races on separate connections** (row lock held on its own connection, both requests confirmed waiting): dispatch vs field cancel, new count vs dispatch, reopen vs dispatch, count vs cancel — each in both orders; 3 simultaneous dispatches; same-key simultaneous; G bypass (refusals, explicit use, recorded, shortage not overridden, other safeguards kept, **automatic expiry**, > 24 h refused by the DB); H go-live boundary, LOADED_CONFIRMED, P28b receipt and re-plan (one RETURN_REDISPATCH, no new SALE/invoice), P28c shortage; I history/audit; **J activation safeguard** (above) | `evidence/backend_P28d_suite_run5.log`, `…_run5_REPEATABLE_READ.log`, `backend_P28_suites_php82.log` |
| Regression | P28c 92/92, P28b 129/129, P28a 54/54 on PHP 8.5.9 and 8.2.33 (databases without M14); full backend suite **85/86 files, 2,085 assertions** (run alone 2026-10-22 18:58:59–19:09:46 UTC; baseline before this change 85/86, 2,084 — +1 = the new P28d wording check) — the one file is `test_ca_sales_export.php` (bootstrap resets only on port 3306); run on 3306: 45/46, the known GST "rate mismatch" failure that belongs to the undeployed GST package (identical on P28c and on the previous P28d build). Earlier runs not used as evidence: one overlapped another session's suite on the same test DBs (42 files failed; discarded, `evidence_history/…INVALID_overlap…`); one gave 84/86 with a single `test_invoice_timestamp_timezone.php` #4 failure (DB `UTC_TIMESTAMP` ~106 s behind the host PHP clock at that moment; code not touched by P28d; passed 10/10 three times alone with clocks in step, and in the clean run) — `evidence_history/…run_A…` | `evidence/backend_suite_P28d_php85.log`, `ca_export_test_P28d_mysql3306.log` |
| Frontend | `tsc -b` clean; vitest **1003/1003** (89 files; 17 new: count dialog, helpers, gated Dispatch, dispatch review with age, out-of-date check, short history, bypass warning + explicit bypass request, older backend unchanged, trip-view loading wording, never-checked vs. reopened-with-history wording) | `evidence/frontend_vitest_P28d.log` |
| Previews (real app, fictional DB, view only — no write request sent) | desktop 1360 px + phone 390 px, no horizontal overflow: not checked; count dialog with a short line; short; matched; dispatch review (who/when/age); order cancelled → out of date; trip view confirmed + print; trip view not recorded; emergency-bypass warning and "Dispatch under emergency bypass"; **wording states** (never checked: "Loading not checked"; reopened with history: "No current valid check" / "No current valid loading check. Confirm loaded quantities again before dispatch.") on a clone of the preview DB, 4/4 PASS | `tests_not_deployed/preview/screenshots/`, `…/screenshots_wording/` (+ `shoot_log.txt`) |
| **Owner walkthrough** (local preview, fictional, VP/2026-27/00002) | owner: LC-1 Short → blocked; LC-2 Matched; reopen → LC-2 invalidated; LC-3 Matched; dispatch popup appeared and owner confirmed — **its detailed contents were not captured in a screenshot**; plan Dispatched, LC-3 used, history kept. Read-only check afterwards: exactly 3 SALE (Rice −10 KG, Oil −4 PCS, Atta −3 BAG), exactly 2 invoices (one per order), no duplicates, no stock movement from the checks. Finding (misleading "no loading check has been recorded" after reopen) fixed here | `evidence/OWNER_PREVIEW_WALKTHROUGH_2026-10-22.md` |
| **Rehearsal** (PHP 8.2 container, deployed P28c layout, DB clone of the fictional P28c state + fictional plans made under P28c: one PLANNED, one DISPATCHED; staged copies owner-only) | P28d preflight accepted over plain P28c; P28c1 installed with its own tools; refusals (M14 before backup, backend before M14, frontend before backend); preflight lists the PLANNED plan; backup; M14 twice; old code with M14 still works; gate ON, then backend, new code answering after 2–3 s; frontend; server check ALL PASS; check FAILS on an unreadable file and a changed src file; bypass OFF; step 8 dry/apply/restore/apply; **a second web server running the backed-up P28c code after go-live: plan dispatch and generic Dispatched refused (500), nothing written**; P28c records/control fingerprint identical at start, after deploy, after rollback and after redeploy; smoke: older tab 409, generic Dispatched 409, short check → 409, recount → dispatch 200, same key replay, new key 409, CONFIRMED + labels, pre-go-live trip "not recorded" with no check; bypass drill (refused without authorisation / > 1440 min; enabled; dispatch needs explicit choice; EMERGENCY_BYPASS label; disable; 1-minute window lapses by itself → refused; expiry recorded); 9 / 9b / M14 SQL refuse with records; no-record case: 9 → previous index, gate off, P28c dispatch 200; 9b → schema identical to pre-M14; redeploy ALL PASS; every installed file 644 | `evidence/rehearsal_P28d.log`, `tests_not_deployed/local_tools/rehearse_P28d.sh` |

## Deployment (owner approval required; P28c1 first is recommended but not required)
Upload this folder to `~/release_staging/`, then on the server, in order (stop on any failure):
1. `bash tools/1_preflight_readonly.sh` — ALL PASS; note the PLANNED plans it lists.
2. `bash tools/2_backup_before_release.sh` → note the backup directory.
3. `bash tools/3_apply_m14.sh <backup dir>` — expected line printed.
4. `bash tools/4_install_backend.sh` — switches the database-enforced loading gate on, then installs the new files and the
   replaced files (routes.php last), then waits until the new code answers; bypass windows 0.
5. `bash tools/5_install_frontend.sh`.
6. `bash tools/6_post_deploy_server_check.sh <backup dir>` — ALL PASS.
7. `bash tools/7_loading_bypass.sh status` — OFF (do **not** enable).
8. `bash tools/8_retire_superseded_rollback_tools.sh` then `--apply`.
9. Owner look-only checks: `POST_DEPLOY_CHECKLIST.md`.

## Recovery
`RECOVERY.md`. Code rollback (`tools/9_rollback.sh`, `9b_rollback_m14.sh`) only while no P28d record exists; after that:
emergency bypass (owner-authorised, bounded) and fix forward.

## Known limitations
* Production's MariaDB isolation level, version and opcache settings are not known locally; both READ COMMITTED and
  REPEATABLE READ were tested; dispatch safety does not depend on opcache timing (database-enforced gate).
* v1 has no "Loaded" column (loaded = planned by rule); variable loading would need a later change (no migration).
* An ordered quantity cannot change in the application today; the fingerprint test of that case uses a direct database
  change (labelled simulation).
* The "Resolved … or written off" wording (proposal D2) is not in this package; it needs the owner's choice.

## A. Approval wording (owner)
> **I approve deployment of P28D_LOADING_CONFIRMATION_2026-10-22 to sadms.shop on top of the deployed P28c backend (src/ 100 files, M12 + M13, ledger 32) and the deployed P28c frontend index.html 107f28e4845a0d356b26a7669f5e706c72db54246fabcc4697ec474f37715602 or P28c1 frontend index.html 1fa2c789154873bd0967cb4fa6dd669ad2431af9fe61c1ea3897bf7ffa1e968b, consisting of: migration M14 2026_10_22_trip_loading_confirmation.sql sha256 aaf99ec0c2dcf38b6b1d52125fe4ed13be0f975e5212ce1d57a00201f86e61e0 (rollback file sha256 7151c5a45459827d981ebe2087dc2b87fd4e067d4b2b076c1feccfc49b25f442) — additive tables for loading checks, their lines and emergency-bypass windows, new vehicle_plans columns, the loading-gate go-live column, LOADED_CONFIRMED as an expected-return basis, and the two database-level loading-gate triggers trg_vp_loading_gate and trg_orders_loading_gate, with no existing row changed; the backend files (sha256, installed with routes.php last): src/Domain/TripLoadingService.php 292eaa572a742eb78eefcb0159ab1cab65831636e0f6eb2e2589bf1f854cfed6 (new); src/Http/Controllers/TripLoadingController.php 02c84b5b63bf1c6c50724c4a44d8eb17edf0771fececebcb911a38fce2a8e708 (new); src/Domain/OrderService.php 8973eccf5979d661dad8784b7d33fb3a7182d5ec83e948159781ddab78cad4a7 (replacing d29e7e1ae975eca4c510e99316dcad0433387851b06463e13bd22201ca61636f); src/Domain/VehiclePlanService.php 1d83bc625168431947f79a184d01dcf1214bd26d2a46ec742b1d56075f98dcb1 (replacing 084c0d04f755c8e2cb035628da06ea45ba6af214037de85af121c6597719508a); src/Domain/TripStockReconciliationService.php a2c9e548706c66ddfe1711ae14d3ba67bed90a0fab1c9a0630f3668eb30b922b (replacing a784d3b3838586252fcd0733e8c2d199be6632642fccd99ee1e59c4d52ea0847); src/Http/Controllers/TripStockReconciliationController.php 74ea1148eb0f3435c67911f34fc3553f1256b06695e8c42578b49c81d901adb2 (replacing d72a5ea16e02977e44d56fb29f9f36f91d510b9461273403f90c2c5e5d069775); src/Http/Controllers/VehiclePlanController.php 84e1586bad5e743db1136dc902cc6dc75d7a654dfec9fc5e10c104961d846b61 (replacing d3b77b509d45a504fcf78ab67d70089b2b013cb66c597dd98e61be1d700f222c); src/routes.php 6f0b080e0b4c5ed0d29da79a89db5fbfb6315a4be8c772490adac37bc064b0ed (replacing 9cfeb476069604f019c3be929d6cb91bba6988244ff9ebb656a031b9cf6ad594); and the frontend build index.html sha256 a8335be9e7b9ebefe18adc7f92686d2b8de7e8dd2194c3f22c07d16b9e6a3eaf (which also contains the P28c1 receipt-dialog wording and the product-name display fix). Step 4 switches the database-enforced loading gate on before swapping the files, so from go-live no vehicle plan can be dispatched without a current Matched loading check, whatever code a web worker is running. Plans already PLANNED need a real loading check and none is to be dispatched only to avoid it; trips already dispatched or completed stay "Loading not recorded" without any backfill. The emergency bypass stays OFF and is not enabled during deployment. Step 1 must confirm, read-only and fresh, the deployed P28c state and list the PLANNED plans; step 2 must complete and verify the backup; every installed file must be mode 644; step 6 must pass in full. Stop on any failed check. If anything fails before any P28d record exists, roll back with tools/9_rollback.sh (and tools/9b_rollback_m14.sh), which switch the gate off first and leave P28b/P28c records, settings and safeguards untouched; once a P28d record exists, recover only by fixing forward, with the emergency bypass used only on my explicit authorisation. Do not change coupgrade.com or the CRM.**
