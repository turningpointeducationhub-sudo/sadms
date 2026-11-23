# P35 — Vehicle assignment before dispatch (Ready for Vehicle Assignment, per-company switch)

**Status: PACKAGED AND REHEARSED LOCALLY, NOT DEPLOYED, SWITCH NOT ENABLED FOR ANY COMPANY.** The owner must approve
with the exact wording in §A first. Requires the deployed P28d + P29 + P29a + P29b + P32 + P30 + P33 + P34 and nothing
newer (§1). **No migration** (ledger stays 34).

* **Rollout (owner, 2026-10-29):**
  1. deploy with the switch OFF for every company;
  2. verify (POST_DEPLOY_CHECKLIST A–B);
  3. **a separate approval** to switch it on for the intended company (POST_DEPLOY_CHECKLIST C).
* **Owner requests:**
  * 2026-10-28: the vehicle-planning workflow;
  * 2026-10-29 round 1: per-company switch, keep the readiness checks, read-only production report;
  * 2026-10-29 round 2: keep the mapping; leave historical orders on their manual path; a correction checklist for the
    waiting plans; a three-language wording review; the baseline failures documented; OFF/ON effects stated.
* **Revision 2 (2026-10-29, round 2; still not deployed):**
  * Wording (en/hi/mr): Hindi and Marathi now name the order-screen button by the label that screen shows (रवाना), not
    "Dispatched". "Yesterday" in Hindi is बीता कल (कल alone also means tomorrow). The switch help now says delivery,
    payment and return steps of orders already dispatched are unchanged. The dispatch-conflict help gives the same steps
    as the correction checklist and names the English-only buttons (Reopen to Draft, Mark as Planned, Loading check,
    Dispatch Vehicle).
  * The three Start Delivery Run readiness messages now give the real correction path: Reopen to Draft → correct →
    Mark as Planned → new loading check.
  * Tests added (no behaviour change):
    * historical orders with the switch on (M11b–e);
    * the correction paths for waiting plans (O1–O9);
    * three-language wording parity (W1–W4).
  * A test-harness fix: the P35 test now stops its server's worker processes.
  * New documents: `WAITING_PLANS_CORRECTION_CHECKLIST.md`, `BASELINE_FAILURES.md`.

* **Revision 3 (2026-10-29, isolation check; still not deployed; tools only, application code unchanged):**
  * Tools 1, 3 and 5 now verify that SADMS's own database connections run at **READ COMMITTED** and **stop** if not
    (`p35_check.php isolation`, I1–I3; §1, §6). Previously the isolation level was only printed as INFO in the
    existing-data report.
  * The production database setting is never changed by any tool.

## 0. Status mapping (verified; confirmed by the owner)

**Packed → save / assign to a vehicle plan → loading check → Start Delivery Run → Dispatched → existing Out for
Delivery step → Delivered.**

SADMS's order chain is strictly linear: `PENDING → APPROVED → PACKED → DISPATCHED → OUT_FOR_DELIVERY → DELIVERED`
(plus CANCELLED / REJECTED). The only way into `DISPATCHED` is from `PACKED`. Stock SALE and the invoice happen **only**
at `DISPATCHED`, exactly once. The on-screen label "Dispatched" (हिंदी/मराठी: रवाना) is unchanged.

| Owner's step | In SADMS (statuses unchanged; nothing renamed or merged) |
|---|---|
| Packed | `PACKED`, shown in New Vehicle Plan as **"Ready for Vehicle Assignment"** |
| Save / assign to a vehicle plan | a relationship, not a status (`vehicle_plan_orders.active_order_id` on a Draft or Planned plan). The order stays `PACKED`. |
| Loading check | the existing P28d Loading check (required since 2026-10-22) |
| Start Delivery Run | the **existing** Dispatch Vehicle action (`POST /vehicle-plans/{id}/dispatch`); no second dispatch action |
| Dispatched | `DISPATCHED`: stock SALE + invoice, once per order |
| Out for Delivery | `OUT_FOR_DELIVERY`, the existing step (driver portal / Delivery Reconciliation / the order screen) |
| Delivered | `DELIVERED` |

* **Saving a plan:** writes the plan and its active memberships only. Each order stays Packed. No status history, stock
  movement or invoice is written. Saved orders are reserved: no other plan can take them.
* **Start Delivery Run:** runs under the plan lock, with the loading gate and the idempotency key. Every member is
  revalidated. If any member fails, nothing starts and one error lists every conflict. Otherwise each member goes
  `PACKED → DISPATCHED` once through the same `OrderService::transition` (one SALE, one invoice). A repeat request with
  the same key writes nothing.
* **Why the switch acts on the step into Dispatched:** in a linear chain, guarding `PACKED → DISPATCHED` puts vehicle
  assignment before Dispatched **and** Out for Delivery. Guarding Out for Delivery would be too late: stock and the
  invoice would already have been posted.
* **Server paths into Dispatched:** only two exist (verified across `src/`):
  * the generic `POST /orders/{id}/status`, guarded by the switch;
  * the plan's Dispatch Vehicle, which is the intended route.

  There is no bulk status endpoint and no direct status write.

## 0a. Date-filter root cause (fixed)
The New Vehicle Plan picker had a field labelled "Plan date" that was sent as `planDate`. The server applied
`DATE(o.order_date) = :planDate` on the **UTC** calendar date, so:
* choosing a date hid Packed orders from earlier days;
* orders booked between 00:00 and 05:30 India time fell on the previous date.

The fix:
* separate **Order date from / to** filters (India dates → 18:30 → 18:30 UTC, half-open);
* quick filters Today / Yesterday / All dates;
* the Plan date no longer filters the list.

## 0b. What changes at installation (switch OFF) and what changes only when a company switches it on

**At installation, for every company (independent of the switch):**

| Area | Change |
|---|---|
| New Vehicle Plan list | **Packed only** ("Ready for Vehicle Assignment"). Approved orders are no longer offered; they appear once packed. Already-assigned and other-company orders are never listed. |
| Date filters | **Order date from/to** in India time, default **today**, plus Today / Yesterday / All dates. The Plan date no longer filters. Older Packed orders are found with Yesterday / All dates and can go on today's plan. |
| Selection | per row, per page, or every matching order across pages (up to 500), with counts. Selections that no longer match are removed, with a notice. |
| Saving a plan / adding orders | all-or-nothing, re-checked on the server under row locks: Packed only for new members, vehicle + driver + at least one order. Conflicts list every order (409 held elsewhere, 422 status, 404 other company). |
| Start Delivery Run | new readiness checks: the vehicle is not deleted, the Driver Master (if set) is not deleted, and a driver name + phone are present. Several non-Packed members are listed in one error. The production report found **no** waiting plan blocked by the new checks. |
| Existing plans | Draft/Planned plans keep their members. A plan with an Approved member can still be marked Planned, but (as before P35) it cannot start until that member is Packed. |
| Company Settings | new card "Dispatch only through a vehicle plan", showing **Off** (Super Admin only) |
| Order screen | **unchanged**: Dispatched (रवाना) is still offered for orders not on a plan |
| Dispatched / Out for Delivery / Delivered / payments / returns / invoices / stock / reports / driver portal | unchanged |

**Only after a Super Admin switches it on for a company (a separate approval):**
* that company's order screen no longer offers Dispatched for Packed orders, and shows "This order leaves the godown
  only on a vehicle plan…";
* the server refuses any generic → Dispatched request for that company's orders (409), from any screen, old tab or API;
* nothing else changes: the same New Vehicle Plan, Start Delivery Run, and every step after Dispatched.

Switching it on or off changes no order, plan, stock or invoice, and never affects another company. The check always
uses the **order's own** company. Every change is audited.

## 0c. Per-company switch details
* **Storage:** the existing `settings` table, key `vehicle_planning.required`, one row per company (unique
  `(tenant_id, key)`). `'1'` = on; `'0'` or no row = off. P35 writes no rows; tool 1 and tool 5 check that none exist.
* **Who:** Company Settings, **Super Admin only** (`GET/PATCH /vehicle-planning-settings`). The company comes from the
  session. A confirmation dialog is shown first, and the audit row (`vehicle_planning_settings`, from → to) is written
  in the same transaction.
* **Server-wide switch:** the server-wide M16 column proposed on 2026-10-28 was **withdrawn** and is not in this
  package. There is exactly one control. The P28d loading gate is a separate, existing, server-wide check on Start
  Delivery Run and is unchanged.

## 0d. Historical Dispatched / Out for Delivery orders (owner decision 2: left on their manual path)
* **1,842 orders** (production report, 2026-10-29) were never on a plan. P35 does not backfill assignments, replay
  dispatch, or touch them.
* **Switching the setting on later does not stop them progressing.** The switch is checked in exactly one place: the
  generic step **into** Dispatched. That step is only possible from Packed, and these orders are already past it.
* Out for Delivery, Delivered, payments, returns (cancellation after dispatch, with the physical-return confirmation)
  and reconciliation do not read the switch.
* **Tested with company A's switch on:** a historical no-plan order went Out for Delivery → Delivered (no second SALE or
  invoice), took a payment, and another was returned (Cancelled, stock back once). The order screen still offers their
  next steps, and nothing was attached to a plan (P35 suite M11–M11e).

## 0e. Production read-only report (2026-10-29) and the waiting plans
* **Report:** `evidence/prod_report_p35_20261029.txt`.
* **Correction checklist:** **`WAITING_PLANS_CORRECTION_CHECKLIST.md`**.
* **8 plans are waiting to start**, all in one company:
  * 7 Planned: VP/2026-27/00003, 00004, 00011, 00014, 00015, 00016, 00019;
  * 1 Draft: 00012.
* **None is blocked by P35's readiness checks.** **All 8 are already refused by the deployed code**, because members
  are not Packed: 19 orders are Approved, and 2 are Cancelled (01339 in 00015; 00801, the only order of 00012).
* **P35 does not change these plans.** The authorised admin corrects them by actual warehouse readiness. The correction
  paths (pack in place; Reopen → remove → Mark as Planned → new Loading check → Dispatch Vehicle) are tested (O1–O9).
* **Loading checks:** Reopen to Draft cancels a plan's loading check, and the old check is then refused. A **new** one
  must be confirmed after Mark as Planned.
  * This applies whether the vehicle, the driver or the orders changed.
  * A check confirmed before an order was cancelled does not let the plan start.

## 1. Required baseline (tool 1 checks it fresh and read-only)
* `src/` = P34's 106 files (`backend/EXPECTED_PRODUCTION_SRC.sha256`), including:
  * OrderService cd5d1019…;
  * VehiclePlanService 1d83bc62…;
  * VehiclePlanController 84e1586b…;
  * OrderController 36ef2dc0…;
  * routes.php d128ec86….
* `VehiclePlanningSettingsController.php` is absent.
* Live `index.html` is cc3f0626… and all its assets are present.
* Ledger has 34 rows; no `vehicle_planning.required` rows exist.
* No release backup is newer than `pre_p34_20261028_072732Z`.
* PHP 8.2.
* **SADMS's database connections run at READ COMMITTED** (`iso_check`). The check connects through SADMS's own
  `Database` class with the live `.env`, so it uses the website's user, DSN and options and includes anything the
  server applies at connect (global default, `init_connect` for that user). It requires:
  * **I1:** the application connection's session isolation is `READ-COMMITTED`;
  * **I2:** a transaction opened exactly as the application opens one is READ COMMITTED according to
    `information_schema.INNODB_TRX`. If the application user cannot see that table (it needs PROCESS), the line is INFO
    and I1 + I3 decide;
  * **I3:** the code that will run (the package's `src/` overlay, and `public_html/index.php`) contains no statement
    that sets the isolation level or a connect-time init command.

  Any FAIL stops the preflight. Tools 3 and 5 repeat the check with the installed code.

## 2. Contents
Backend (`backend/files`, sha256 in `backend/DEPLOY_FILES.sha256`; diffs in `backend/patches/`):

| File | sha256 | |
|---|---|---|
| src/Http/Controllers/VehiclePlanningSettingsController.php | 2e501d2380eb41b6e265b7132bc83a95379c80074e33bcd626423665882dafc6 | new |
| src/Domain/OrderService.php | aeedb5165d85dacb90d9afee7df94e0a5e44574adf405ca879b29bf415e6f9eb | replaces cd5d1019… (79 lines added, none changed) |
| src/Domain/VehiclePlanService.php | d30761fd09fcd6e2ff2f3cbdd500f3571fdb18db7dcf56c710247e6b6a1f4091 | replaces 1d83bc62… |
| src/Http/Controllers/VehiclePlanController.php | 7f08c76da7c086c24efda5262603c892a349c16bd0f6487897012d1eab7e1588 | replaces 84e1586b… |
| src/Http/Controllers/OrderController.php | 959444dc63328c8760b8e8ca17564ce3a1a628d0bbbff31e14afa20c28e5188a | replaces 36ef2dc0… |
| src/routes.php | bd196252fff9e83a744602c708634e12c9102707de461a5cc0557c2aefd64ed7 | replaces d128ec86…; adds only GET/PATCH /vehicle-planning-settings (Super Admin) |

After P35, `src/` has 107 files (`backend/EXPECTED_SRC_AFTER_P35.sha256`). The other 101 are byte-identical to P34.

Frontend: `frontend/dist`, index.html **056f2734c1311163c3e35aa8b1fa61fc0e57935282b02e620818c9de9c17b87c** (see
`frontend/UPLOAD_FILES.sha256` and `frontend/NEW_ASSETS.txt`). Source maps are kept out of the upload. Changed sources
and diffs are in `frontend/src_changed`.

## 3. Wording review (en / hi / mr) — owner decision 4
Reviewed for consistency with the business rule and with what each screen actually shows:
* Company Settings card and its confirmations;
* the eligibility list (title, help, empty state, counts, selection notice);
* the date filters and quick filters;
* the save-conflict panel and the dispatch-conflict panel;
* the order-screen notice.

`tests/frontend/P35.wordingParity.test.ts` pins this. Every `vp.*` / `vps.*` key exists in all three languages with
the same placeholders. Hindi and Marathi use the order screen's own Dispatched label (रवाना). All three conflict helps
give the same steps.

* **Labels that stay English in every language** (pre-existing screens, not changed by P35): Vehicle Plans, New Vehicle
  Plan, Reopen to Draft, Mark as Planned, Loading check, Dispatch Vehicle, Company Settings. The translated texts name
  them in English so a user can find them.
* **Server messages** (refusals, conflict lines, readiness checks) are English in every language, as everywhere in
  SADMS today. The translated panels frame them; the order numbers and steps are the same.
* The review was done by the developer, not a native speaker. A native speaker's read is still advised, and is a
  checklist row (POST_DEPLOY_CHECKLIST B4).

## 4. Known limitations / open items
* Historical no-plan orders stay on their manual path (owner decision); nothing links them to plans.
* Server messages are English only (existing convention).
* Pre-existing, not P35:
  * under REPEATABLE READ, two P28b/P28c concurrency cases fail (production uses READ COMMITTED, where they pass);
  * the CA export's rate-mismatch warning belongs to the undeployed GST package.

  See `BASELINE_FAILURES.md`.

## 5. Install order and intermediate states
Backend first, in this order:

1. **The new controller.** Nothing references it until routes.php is replaced.
2. **OrderService.** With no rows, every company is off, which is the existing behaviour.
3. **VehiclePlanService, then VehiclePlanController.** The Packed-only rule and the readiness checks take effect.
4. **OrderController.**
5. **routes.php.** Adds the settings routes in one atomic rename.

The P34 page works against the P35 backend. Tool 4 refuses until tool 3 has run.

Rollback runs in reverse: P34 `index.html`; then routes, OrderController, VehiclePlanController, VehiclePlanService and
OrderService are restored; then the new controller is removed.

## 6. Deployment (only after the owner's §A approval), on the server, from the staged package
```
cd ~/release_staging/P35_VEHICLE_PLAN_READINESS_2026-10-29
bash tools/1_preflight_readonly.sh               # PREFLIGHT: ALL PASS — live P34 file hashes, index, ledger 34, no switch rows,
                                                 #   package code run read-only on live data (7 checks per company). FAIL → stop
BK=$(bash tools/2_backup_before_release.sh)      # verified backup of the 5 replaced files + index.html — prints the backup dir
bash tools/3_install_backend.sh "$BK"            # new, then replaced files; src = 107; routes 401 in consecutive rounds; code check
bash tools/4_install_frontend.sh                 # new assets, index.html last (refuses unless the live index is P34's cc3f0626)
bash tools/5_post_deploy_server_check.sh "$BK"   # SERVER CHECK: ALL PASS — run once, never re-run to obtain a pass
```
* **Upload:** `COPYFILE_DISABLE=1 tar | ssh sadms-hostinger` (umask 077). Compare the archive's sha256, then run
  `sha256sum -c SHA256SUMS`.
* Every installed file is set to mode 644. No tool uses process substitution (the host has no /dev/fd).
* **Deployment never turns the switch on.** Tool 5 fails if any company has it on.

`tools/p35_check.php` runs inside a READ ONLY transaction, with plain reads (no FOR UPDATE). For each company it makes
**7 checks** against independent SQL (and, before them, the isolation check I1–I3 of §1):
1. the Ready list = Packed orders with no active plan;
2. no other status, deleted, other-company or assigned order appears, and older orders are included;
3. the re-plan list equals SQL;
4. the India-day range is 18:30 → 18:30 UTC;
5. the switch is read from the company's own row;
6. no order has two active memberships;
7. nothing was written.

Tool 0 is the read-only existing-data report (§0e).

## 7. Rollback: `tools/9_rollback.sh <backup dir>` returns exactly to the deployed P34
* **Preflight fails → STOP.** Nothing changed: no backup, no rollback.
* **A step fails after changes began →** run `bash tools/9_rollback.sh "$BK" --check` (read-only). Roll back only if it
  passes.
  * The guard refuses (nothing changed) if:
    * a later release backup exists;
    * a live `src/` file is neither the P34 nor the P35 version;
    * the live `index.html` is neither P34's nor P35's.
  * Never force a refused rollback.
* **What the rollback does:**
  * restores P34 `index.html`;
  * restores the 5 replaced files;
  * removes the new controller;
  * requires `src/` = P34's 106 files and waits for the routes to answer 401;
  * moves its backup to `~/sadms_release_backups/rolled_back/`, so P34's own guarded rollback is not blocked.
* **Data:**
  * no migration to undo;
  * switch rows and their audit entries are **kept**. P34 does not read them, so every company returns to the generic
    Dispatched flow (rehearsed).
  * Plans, memberships, orders, stock and invoices are untouched.
* **Order once P35 is live:** P35 → P34 → … → P28d. P34's rollback refuses while P35 is live (rehearsed).

## 8. Verification (local; not production)
See `evidence/TEST_RESULTS.md` and `BASELINE_FAILURES.md`.

## A. Approval wording (the owner copies this exactly to authorise production)

> **I approve deployment of P35_VEHICLE_PLAN_READINESS_2026-10-29 (tools/_p35.sh sha256 11faacf00d0dca30a6880a058179e80cd04609b633508ae668b1a99b020f00ad, tools/p35_check.php sha256 5b5f25663348638fe2eb664c40910fc8a98486f590c01f8e27a4902284b21038) to sadms.shop on top of the deployed P28d + P29 + P29a + P29b + P32 + P30 + P33 + P34 state (src/ 106 files with routes.php d128ec861acc964ee337abfe8469bfebd12741fe5c583693143056c2679334fc, ledger 34, frontend index.html cc3f0626b5ff60cb921bbe14f4d345ba2ba7a42b0a1827e7c0c57c9a1679c901, and no later deployment), consisting of: src/Http/Controllers/VehiclePlanningSettingsController.php 2e501d2380eb41b6e265b7132bc83a95379c80074e33bcd626423665882dafc6 (new); src/Domain/OrderService.php aeedb5165d85dacb90d9afee7df94e0a5e44574adf405ca879b29bf415e6f9eb; src/Domain/VehiclePlanService.php d30761fd09fcd6e2ff2f3cbdd500f3571fdb18db7dcf56c710247e6b6a1f4091; src/Http/Controllers/VehiclePlanController.php 7f08c76da7c086c24efda5262603c892a349c16bd0f6487897012d1eab7e1588; src/Http/Controllers/OrderController.php 959444dc63328c8760b8e8ca17564ce3a1a628d0bbbff31e14afa20c28e5188a; src/routes.php bd196252fff9e83a744602c708634e12c9102707de461a5cc0557c2aefd64ed7 (adding only GET/PATCH /vehicle-planning-settings for Super Admin); and the frontend build index.html 056f2734c1311163c3e35aa8b1fa61fc0e57935282b02e620818c9de9c17b87c — Packed-only "Ready for Vehicle Assignment" list with order-date filters separate from the plan date, all-or-nothing plan saves that keep orders Packed, Start Delivery Run through the existing Dispatch Vehicle action with the readiness checks, stock and invoice at Dispatched exactly once, and the per-company "Dispatch only through a vehicle plan" setting left OFF for every company, with no migration, no data written, no change to the 8 waiting plans or the historical Dispatched / Out for Delivery orders, no new stock or invoice behaviour, and no change to P28d/P29/P29a/P29b/P32/P30/P33/P34 behaviour. Step 1 must confirm, read-only and fresh, the deployed state above, confirm that SADMS's own database connections run at READ COMMITTED (application connection, application transaction, and no isolation override in the code), and pass the read-only check of the package code; if it fails, stop without backup or rollback, and do not change the database isolation setting. Step 2 must complete and verify the backup; every installed file must be mode 644; steps 3 and 5 must pass the isolation check and the read-only check (7 per company); step 5 must pass in full on its single run. If a step fails after changes began, run tools/9_rollback.sh --check first and roll back only if it passes; never force a refused rollback. Do not enable the setting for any company (that needs a separate approval), do not correct any plan or order, and do not change coupgrade.com or the CRM.**
