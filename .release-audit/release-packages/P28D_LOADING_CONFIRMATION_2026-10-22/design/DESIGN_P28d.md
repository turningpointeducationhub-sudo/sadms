# P28d — Loading confirmation: design for owner review

Status: **DESIGN AND STATIC PREVIEWS ONLY (2026-10-22).** No application code, migration, database or production
record was changed. Not to be implemented until the owner has reviewed this design.

Sources: original design `work/P28_trip_stock_reconciliation_design/DESIGN.md` (§1 step 2, §3.2, §4 symbol L, §5,
§6, §9, §10 P28d row, §11 rollout, §14.1 versioned confirmation, §14.4 go-live), the P28c design
`work/P28c_shortage_loss_signoff_design/DESIGN_P28c.md`, and the **deployed P28c tree**
`work/P28c_shortage_loss_signoff/tree` (= production, index 107f28e4). Line references below are to
`apps/api-php/src/Domain/VehiclePlanService.php` (VPS) and `OrderService.php` (OS) in that tree.
Where this document differs from the original §14.1, this document wins: it is fitted to what P28c actually does.

---

## 1. In plain words

1. **Plan** the trip as today: add orders → **Mark as Planned**. Nothing changes here.
2. **Confirm Loaded Quantities** (new, Super Admin, at the godown, plan must be PLANNED). The screen lists every
   planned line: order, shop, product, unit, planned quantity. For each line the admin enters what was physically
   put on the vehicle, then presses **Record loading check**.
   - Every line equals the plan → the check is **Matched**. Dispatch becomes available.
   - Any line is less than the plan → the check is **Short**. It is saved so everyone can see what is short. Dispatch
     stays blocked. The office either waits for stock and records a new check, or reopens the plan and changes it.
     **Orders and invoices are never reduced automatically.**
   - More than planned is refused ("load only the planned quantity").
   - Recording a check never changes stock, orders, invoices, payments or reservations.
3. **Dispatch Vehicle**. This is the existing dispatch, unchanged in what it does: stock leaves once (SALE / re-plan
   RETURN_REDISPATCH) and invoices are raised once. Now it only proceeds if the Matched check the admin saw is still
   valid for exactly this plan version and these quantities.
4. **Any relevant change makes the check invalid.** Reopen to Draft, adding or removing an order, a member order
   being cancelled, or any quantity change all invalidate it. The screen then says "Plan changed after loading was
   confirmed — check loading again". Nothing is carried over.
5. Everything after dispatch stays exactly as deployed in P28b/P28c: driver delivery, Complete Plan, expected
   returns, receipts, shortages, loss approval, damaged decisions, recovery, corrections, sign-off/Reopen,
   cancellation guard. The only visible change is that a confirmed trip is labelled **"Loaded (confirmed LC-n)"**
   instead of "Planned quantities only — physical loading is not recorded".

---

## 2. Deployed behaviour this design builds on (verified in the P28c tree, 2026-10-22)

| # | Fact | Where |
|---|---|---|
| B1 | Plan contents can change **only in DRAFT**. Vehicle, driver, godown, notes, add order, remove order and both resequences all call `assertDraft()` | VPS `update`:103, `addOrder`:254, `removeOrder`:273, `resequence`:564, `resequenceStops`:617 |
| B2 | PLANNED → DRAFT only through **Reopen to Draft**; DRAFT/PLANNED → CANCELLED through plan Cancel (removes all memberships) | VPS `transitionToDraft`:853, `cancel`:884 |
| B3 | The planned quantity is a snapshot written when the order is added: `vehicle_plan_order_items.planned_qty` = exact remaining quantity; an item with a pending return is skipped | VPS `snapshotOrderItems`:2918 |
| B4 | Dispatch locks the plan row, requires PLANNED, locks member orders id-ascending `FOR UPDATE`, validates all members first, then FIRST_TIME → `OrderService::transition(DISPATCHED)` (SALE of `order_items.quantity` + invoice), REPLAN → one RETURN_REDISPATCH per product. A deadlock retries the **whole** transaction | VPS `dispatchPlan`:946, `attemptDispatch`:993; OS `deductStock`:860 |
| B5 | A repeated dispatch today waits on the plan lock, then sees DISPATCHED → 409 "Only a PLANNED vehicle plan can be dispatched." Nothing is done twice, but the browser shows an error | VPS:1004 |
| B6 | **A member order can be cancelled while its plan is PLANNED**: by the office, and also by a Sales Executive or Retailer from APPROVED/PACKED if no invoice exists. The cancel path locks only the order row and does not touch the plan. Dispatch then refuses the cancelled member | OS:340, `FIELD_CANCELLABLE_FROM` |
| B7 | No code path updates `order_items.quantity` after the order is created (searched the whole `src/`) | — |
| B8 | Lock order everywhere: plan row → order rows (id asc) → product rows. The cancel path takes order → product and never the plan | VPS, OS |
| B9 | Trip view, print and Excel say "Planned quantities only — physical loading is not recorded"; Excel and print say "Not a loading document". Expected returns carry `quantity_basis = PLANNED_LOADING_NOT_RECORDED` (the only enum value) | TripStockReconciliationService:622, controller:114/279, `TripStockReconciliationSection.tsx`:176, M12 |
| B10 | `trip_reconciliation_control` (single row: go-live, writes mode, legacy cancel exception) + `_log`; changed only by the deployment tool 7 | M12 |
| B11 | Plan detail already shows a planned **Product Loading Summary** per product | `VehiclePlanDetailPage.tsx`:412 |

Consequence of B1/B2: while a plan is PLANNED, its own content cannot change. The plan-side change points are
**Reopen**, **Cancel**, and edits in DRAFT. The order-side change points (B6, closures, deliveries on a re-planned order)
do **not** take the plan lock, and must not start doing so, because order → plan would invert the lock order. So they
are caught by recomputing a fingerprint at dispatch, after the order rows are locked (§5).

---

## 3. Agreed rules (owner) and how each is met

| Rule | Met by |
|---|---|
| R1 Super Admin records physically loaded quantities before dispatch | New loading-check action, SUPER_ADMIN only, plan PLANNED (§6) |
| R2 v1: every loaded line must equal the plan; a shortage blocks dispatch; no automatic reduction | Result MATCHED only if all lines are equal; SHORT checks can never be used to dispatch; no write to orders, plan, invoices (§6) |
| R3 Any relevant plan/order/quantity change invalidates the confirmation | `content_version` bump + supersede under the plan lock for plan-side writes; fingerprint + member-eligibility recomputed for order-side changes (§5) |
| R4 Dispatch validates the exact confirmation, plan version and fingerprint under locks | Dispatch carries `loadingCheckId`; validated after plan + order locks, inside the dispatch transaction (§7) |
| R5 Loading confirmation creates no stock movement or invoice; dispatch does them, once | The check writes only its own two tables + audit; dispatch body unchanged; dispatch idempotency (§7) |
| R6 No invented confirmations for older trips | No backfill. Trips dispatched before P28d get `loading_evidence = NOT_RECORDED` (§9) |
| R7 Preserve return, loss, correction, sign-off and stock-reservation safeguards | No change to DeliveryReturnService, TripReconciliationActionsService, OrderService create/cancel guards; regression suites P26/P28b/P28c run unchanged (§11) |

---

## 4. Data model — migration M14 (additive only)

```
vehicle_plan_loading_checks
  id CHAR(36) PK, tenant_id, vehicle_plan_id FK, check_no INT          -- LC-1, LC-2 … per plan
  result ENUM('MATCHED','SHORT') NOT NULL
  plan_content_version INT NOT NULL                                     -- the plan version it was taken on
  content_fingerprint CHAR(64) NOT NULL                                 -- §5
  godown_id FK NULL                                                     -- the plan's starting godown at check time
  checked_by_user_id FK, checked_at DATETIME(3), note VARCHAR(500) NULL
  superseded_at DATETIME(3) NULL,
  superseded_reason ENUM('NEWER_CHECK','PLAN_REOPENED','PLAN_CANCELLED','PLAN_EDITED') NULL
  used_for_dispatch_at DATETIME(3) NULL                                 -- set by dispatch, once
  idempotency_key VARCHAR(64), request_fingerprint CHAR(64)
  active_plan_id CHAR(36) AS (IF(superseded_at IS NULL, vehicle_plan_id, NULL)) STORED
  UNIQUE(tenant_id, idempotency_key), UNIQUE(vehicle_plan_id, check_no), UNIQUE(active_plan_id)   -- at most one active check

vehicle_plan_loading_check_lines
  id, check_id FK, vehicle_plan_order_item_id FK, vehicle_plan_order_id FK, order_id FK, order_item_id FK,
  product_id FK, unit_code, planned_qty DECIMAL, loaded_qty DECIMAL,
  CHECK(loaded_qty >= 0 AND loaded_qty <= planned_qty), UNIQUE(check_id, vehicle_plan_order_item_id)

vehicle_plans
  + content_version INT NOT NULL DEFAULT 0
  + loading_evidence ENUM('CONFIRMED','NOT_RECORDED') NULL              -- written by dispatch only
  + dispatch_loading_check_id CHAR(36) NULL FK
  + dispatch_idempotency_key VARCHAR(64) NULL, dispatch_request_fingerprint CHAR(64) NULL
    UNIQUE(tenant_id, dispatch_idempotency_key)

trip_return_expectations.quantity_basis
  ENUM('PLANNED_LOADING_NOT_RECORDED') → ENUM('PLANNED_LOADING_NOT_RECORDED','LOADED_CONFIRMED')   -- widen only

trip_reconciliation_control
  + loading_gate_go_live_at DATETIME(3) NULL                            -- set when M14 completes
  (+ loading_gate_mode only if the owner chooses an emergency mode, decision Q3)
```

`loaded_qty` exists although v1 forces it to equal the plan for a MATCHED check, so that variable loading later needs
no migration. SHORT checks keep the real counted figures. No existing row is updated by M14 except the single
control row (`loading_gate_go_live_at`) and the version column default.

---

## 5. What "still valid" means

A Matched check is **valid for dispatch** only if all four hold, evaluated inside the dispatch transaction after the plan
row and the member order rows are locked:

1. it is the plan's **active** check (`superseded_at IS NULL`) and `result = MATCHED`;
2. `check.plan_content_version = vehicle_plans.content_version`;
3. `check.content_fingerprint` = the fingerprint **recomputed now**;
4. every member order is still dispatchable (existing validate-all-first, B4/B6). A cancelled member fails here.

**Fingerprint** = sha256 of the plan's godown id and vehicle id, followed by, for every active membership ordered by
(vehicle_plan_order_id, order_item_id):
`vehicle_plan_order_id | order_id | order_item_id | product_id | unit_code | planned_qty | order_items.quantity | exact remaining qty`
(quantities normalised to the unit's `decimal_places`). "Exact remaining" is the same
`RemainingQuantityService::forOrderItemsExact` value the snapshot used, so a closure, delivery or return on a re-planned
order after the check changes the fingerprint. Order **status** is deliberately not hashed (APPROVED → PACKED
after the check must not invalidate it). Cancellation is caught by point 4.

**Version bumps** (`content_version + 1`, under the plan lock, in the same transaction as the change; any active check
is superseded with the reason): `update` (PLAN_EDITED), `addOrder`, `removeOrder` (PLAN_EDITED), `transitionToDraft`
(PLAN_REOPENED), `cancel` (PLAN_CANCELLED). Resequencing stops does not change goods and does not bump. Because of B1,
in practice the bump that matters is **Reopen**. The others are defence in depth.

Order-side changes write nothing to the plan. The screen computes validity on every read (the same four points, without
locks) and shows *why* a check is no longer valid ("SO/… was cancelled after loading was confirmed").

---

## 6. Record loading check

`POST /vehicle-plans/{id}/loading-checks`, SUPER_ADMIN
`{ idempotencyKey, basedOnContentVersion, note?, lines: [{ vehiclePlanOrderItemId, loadedQty }] }`

Inside one transaction: lock plan → plan must be PLANNED and the P28b writes mode not ALL_PAUSED →
`basedOnContentVersion` must equal the current version (else 409 "The plan changed while loading was being counted —
reload and count again") → lock member orders id-ascending (`FOR UPDATE`, same order as dispatch) → the request must
name **every** active planned line exactly once and nothing else → each `loadedQty` ≥ 0, ≤ planned, and obeys the unit's
`decimal_places` → compute the result (all equal → MATCHED, else SHORT) and the fingerprint → supersede the previous
active check (NEWER_CHECK) → insert check + lines → audit `trip_loading_checked` (check no., result, short lines).
No other table is written. An exact replay of the key returns the original check. The same key with different content
gives 409.

A SHORT check shows per line "Short by 1 BAG". The two exits are only the existing ones: record a new check once the
goods are there, or **Reopen to Draft** and change the plan (remove the order, or plan it for another trip).

---

## 7. Dispatch

`POST /vehicle-plans/{id}/dispatch` gains a body `{ idempotencyKey, loadingCheckId }`. The order of operations, with only
the steps marked ★ new:

1. Lock plan row.
2. ★ If the plan is DISPATCHED and `dispatch_idempotency_key` = this key with the same request fingerprint → return the
   original result (200, `replayed: true`). **Nothing is executed again.**
3. If not PLANNED → 409. ★ If DISPATCHED by another request: "Already dispatched at 10:32 using LC-3. Nothing was done
   again."
4. Lock member orders id-ascending; existing validate-all-first (cancelled/ineligible members refused here).
5. ★ If the plan is under the loading gate (§9): `loadingCheckId` must satisfy §5 points 1–3, using the fingerprint
   recomputed now. Otherwise 409 with the specific reason (missing / short / superseded / plan changed / quantities
   changed).
6. Existing reconsumption, aggregate stock check, FIRST_TIME `OrderService::transition`, REPLAN RETURN_REDISPATCH:
   **unchanged**.
7. ★ Set `loading_evidence = 'CONFIRMED'`, `dispatch_loading_check_id`, `used_for_dispatch_at`, dispatch key/fingerprint;
   existing status/`dispatched_at` update; audit `dispatched` with the check number.

A deadlock retry repeats the whole transaction, including step 5, so it can never dispatch on a check that became stale
in between. The old frontend (no body) gets a clear 409 "Confirm loaded quantities first". It fails closed.

---

## 8. After dispatch — what changes and what does not

| Area | Change |
|---|---|
| Complete Plan expectations | Same quantities (L = P in v1). `quantity_basis = LOADED_CONFIRMED` when `loading_evidence = CONFIRMED`, else unchanged |
| Trip view / print / Excel header | Confirmed: "Loaded: confirmed LC-3 by ‹admin›, 21 Oct 10:05 — every line as planned". Not recorded: "Loading not recorded (dispatched before loading confirmation started)". The print keeps "not a loading document" only for not-recorded trips |
| Trip view columns | "Planned" stays. For confirmed trips a "Loaded" column shows the check's `loaded_qty` |
| Plan detail | New card "Loading check" (status, last check, history LC-1…n); Dispatch button enabled only with a valid Matched check, and otherwise shows the reason |
| Returns, receipts, shortages, losses, damaged decisions, recovery, corrections, sign-off/Reopen, cancellation guard, legacy exception (DISABLED), order-creation stock lock, reservations, credit notes, payments, CA export | **No change** |

---

## 9. Plans that already exist at go-live

`loading_gate_go_live_at` = the moment M14 completes. The rule follows the plan's state at that moment:

| State at go-live | What happens |
|---|---|
| DRAFT | Normal: Mark as Planned → check loading → dispatch |
| PLANNED | **Recommended (Q1): needs a loading check before dispatch**, like any new plan. This invents nothing: the admin counts what is on the vehicle now. The deployment preflight lists these plans so the owner can dispatch them *before* deployment instead |
| DISPATCHED (vehicle out) | No check is required or created. `loading_evidence = NOT_RECORDED`. Labelled "Loading not recorded (dispatched before loading confirmation started)". Driver delivery, Complete Plan and returns work exactly as now; expectations keep basis PLANNED_LOADING_NOT_RECORDED |
| COMPLETED / signed off / legacy | Unchanged; same "not recorded" label; no backfill (D4) |
| CANCELLED | Unchanged |
| Order re-planned after go-live onto a new plan | The new plan follows the gate (it is dispatched after go-live) |

The migration sets `loading_evidence = NOT_RECORDED` for every plan with `dispatched_at IS NOT NULL` at go-live. This is a
statement about missing evidence, not a confirmation. Nothing else is backfilled.

---

## 10. Worked example (fictional data)

Plan **VP/TEST/0042**, vehicle MH 00 AB 0000, driver Test Driver, godown Demo Godown. Orders:
- SO/TEST/0101, Demo Kirana: Fictional Rice **10 KG**, Fictional Oil **4 PCS**
- SO/TEST/0102, Sample Stores: Fictional Atta **3 BAG**

| Step | Action | Result |
|---|---|---|
| 1 | Mark as Planned (content version 3) | Dispatch disabled: "Confirm loaded quantities first" |
| 2 **Shortage** | LC-1: Rice 10, Oil 4, Atta **2** | **Short** — "Atta short by 1 BAG". Dispatch stays disabled. Orders, invoices, stock, reservations unchanged. Office decides to wait for stock |
| 3 | Atta arrives (existing stock entry, outside P28d); LC-2: 10 / 4 / 3 | **Matched**. LC-1 superseded (NEWER_CHECK). Dispatch enabled, dialog shows "LC-2, 3 lines, checked 15 min ago" |
| 4 **Plan change after confirmation** | Sample Stores asks to deliver tomorrow. Office: Reopen to Draft → remove SO/TEST/0102 → Mark as Planned | Reopen supersedes LC-2 (PLAN_REOPENED), version 3 → 4 → 5. Dispatch disabled: "Plan changed after loading was confirmed (LC-2) — check loading again". The atta is unloaded. SO/TEST/0102 stays PACKED, untouched, free for another plan |
| 4b (variation) | Instead, a sales executive cancels SO/TEST/0102 after LC-2 | Plan version unchanged, but the screen shows LC-2 "no longer valid — SO/TEST/0102 was cancelled after loading was confirmed". Dispatch with LC-2 → 409. Office reopens, removes it, rechecks |
| 5 | LC-3: Rice 10, Oil 4 | Matched for version 5 |
| 6 Dispatch | Dispatch with LC-3, key K1 | Existing dispatch: SALE −10 KG rice, −4 PCS oil, one invoice for SO/TEST/0101; `loading_evidence = CONFIRMED (LC-3)` |
| 7 **Repeated request** | Network dropped; the browser resends K1. Separately, a second tab presses Dispatch (key K2) | K1 → 200 with the original result (`replayed`): no new movement, no new invoice. K2 → 409 "Already dispatched at 10:32 using LC-3. Nothing was done again." Stock ledger: exactly one SALE per line |
| 8 | Driver delivers 10 rice, 3 oil (1 not accepted); Complete Plan | Unchanged P28b/P28c flow. The 1 PCS oil is expected back, basis "loaded (confirmed)" |

Stock over the whole example: rice −10, oil −4 (+1 when the returned PCS is restocked on receipt), atta 0.
LC-1/LC-2/LC-3 never moved stock.

---

## 11. Testing plan (when implementation is approved)

Isolated local DB `sadms_p28d_trip_test` on the local container `sadms-p24-db` (port 3324), fictional fixtures only,
built from the P28c schema + M14. Check Docker readiness and the host/VM clock skew first. Restart Docker Desktop if
needed; never reset it; keep volumes. One suite at a time on a database (`run_backend_tests.sh` kills `php -S`).

- Check: matched / short / over-planned refused / missing or extra line refused / unit decimals / replay / key conflict /
  stale `basedOnContentVersion` / non-PLANNED refused / writes paused refused / role.
- Invalidation: reopen, cancel plan, edit in draft, add/remove order, member order cancelled (office and sales
  executive), closure on a re-planned member, re-plan membership.
- Dispatch: no check / short / superseded / version mismatch / fingerprint mismatch → 409 and **zero** writes (table
  fingerprint before and after); valid → identical stock movements and invoices to P28c dispatch on the same fixture;
  replay K1 → no second SALE, invoice, RETURN_REDISPATCH or audit row; K2 → 409; old frontend (no body) → 409.
- Concurrency (`PHP_CLI_SERVER_WORKERS=4`): dispatch vs. a sales-executive cancel, 4 rounds; dispatch vs. a new check;
  double dispatch. Exactly one outcome each, no deadlock left unretried.
- Go-live: plans DISPATCHED/COMPLETED before M14 get NOT_RECORDED; a PLANNED one needs a check (per Q1).
- Regression: P26, P28b (129), P28c (92) suites and vitest unchanged; trip view of legacy and P28b/P28c trips unchanged
  apart from the loading label.

## 12. Rollout and recovery (outline)

Package P28d with the usual tools 1–9: preflight (lists PLANNED plans, counts), backup, M14, backend with `routes.php`
last, frontend, server check, then rehearsal on a sim_prod clone. Before any loading check exists, rollback is code +
M14 rollback. **Once any check or confirmed dispatch exists: pause and fix forward only.** Older code is never restored.
The emergency path, if dispatch itself is blocked by a defect, is decision Q3.

## 13. Decisions still needed from the owner

| # | Question | Recommendation |
|---|---|---|
| Q1 | Plans already PLANNED (not dispatched) at go-live: need a loading check, or may they dispatch once without one (labelled "not recorded")? | Need a check (nothing invented; one count). The preflight lists them so they can be dispatched before deployment |
| Q2 | Does a Matched check expire, e.g. at the end of the business day (Asia/Kolkata), if the vehicle stands loaded overnight? | No expiry in v1. The dispatch dialog shows the check's age. Overnight loading is handled by the admin re-checking if anything was touched |
| Q3 | If a P28d defect blocks all dispatches, should a deployment-tool-only emergency mode allow dispatch without a check (trip labelled "loading not recorded — emergency mode", logged in the control log)? | Yes, tool-only (never in the UI), like the P28b pause modes. Otherwise a defect stops deliveries until a fix is deployed |
| Q4 | Should the loading check be printable as a loading sheet with signature lines (loaded by / driver)? | Optional. The screen record is enough for v1; a print can follow without a migration |

Already decided and not reopened: Super Admin only; exact match in v1; a shortage blocks dispatch; no automatic
reduction; any change invalidates; no stock or invoice from the check; no backfill; safeguards preserved; the same admin
may check and dispatch (as P28c O2).

---

## 14. Owner decisions (2026-10-22) and implementation notes (implemented locally: `work/P28d_loading_confirmation`)

Decisions: Q1 — PLANNED plans at go-live need a real loading check (preflight lists them; none is dispatched to avoid
it); already dispatched / completed trips stay "Loading not recorded", no backfill. Q2 — no expiry; the dispatch review
shows who confirmed, when and how long ago; a recount replaces the check and earlier checks stay in history. Q3 — a
server-tool-only emergency bypass, off by default, bounded, recorded (§15). Q4 — no new signature sheet; the Vehicle Plan
Summary is unchanged.

Where the implementation differs from §4–§9 above (deliberately):
* **Active check marker.** `active_marker` (1 / NULL) with UNIQUE(plan, marker) instead of a generated column (MariaDB
  11.8 refuses that expression); CHECK constraints tie it to `superseded_at`.
* **No backfill write at all.** M14 leaves every existing plan untouched (verified by the migration). A NULL
  `loading_evidence` on a dispatched plan reads as "Loading not recorded (dispatched before loading confirmation
  started)". Dispatches made while the gate is off write `NOT_RECORDED`.
* **Gate switch, database-enforced.** Install step 4 sets `loading_gate_go_live_at` FIRST, then swaps the files; two M14
  triggers refuse any plan dispatch without the evidence written in the same statement and any order dispatch of a
  DRAFT/PLANNED plan member outside that plan's own dispatch — so stale PHP workers (opcache revalidation ~3 s on the
  rehearsal server) and requests already in flight cannot dispatch without a check. The step-4 HTTP probe only confirms the
  new code is being served. Never set by the migration.
* **Older code paths.** VehiclePlanService/OrderService reach the new TripLoadingService only when M14 is present, and
  tolerate missing tables/columns (older test databases load them without the autoloader) — same pattern as P28b.
* **Every dispatch entry point.** Besides Dispatch Vehicle, the generic order-status endpoint now refuses DISPATCHED for an
  order that is on a DRAFT or PLANNED vehicle plan once the gate is live (it would otherwise send goods out around the
  check). Orders never put on a vehicle plan keep the generic Dispatched button.
* **Loading checks are not paused by the P28b/P28c recovery modes** (a pause must not stop deliveries); the emergency
  bypass is the P28d recovery switch.
* **Transient error 1020** ("record has changed since last read", MariaDB snapshot isolation) is now retried like a
  deadlock by dispatch / Complete Plan, and by recording a check — the whole attempt rolled back first, so nothing doubles.
* **No "Loaded" column** on the trip view/print/Excel: in v1 loaded = planned by construction, so the header line says
  "Loaded: confirmed LC-n by … — every line as planned" and the Excel note says the same. A column follows with variable
  loading.

## 15. Emergency bypass — exact behaviour
* Only `tools/7_loading_bypass.sh` (on the server) can open a window. The application has no code path that creates one;
  the deployment never runs `enable`.
* `enable` requires `--i-have-owner-authorisation`, `--authorised-by <owner>`, `--ref <reference, 10+ chars>`,
  `--reason <10+ chars>` and `--minutes 1..1440`; the table CHECK refuses any window longer than 24 h. Refused while
  another window is in force or the gate is not live.
* A window is in force while `ended_at IS NULL AND enabled_at <= now < expires_at` (database clock). It **lapses by itself**
  at `expires_at` — no job, no write. `record-expiry` (also run by `enable` / `disable`) records a lapsed window as
  `EXPIRED` with `ended_at = expires_at`. `disable "<why>"` ends it early (`DISABLED`).
* Logged in `trip_reconciliation_control_log`: activation (`loading_bypass` OFF → ON until …), expiry / deactivation,
  and **every dispatch that uses a window** (`loading_bypass_used`, written in the dispatch transaction — no log row, no
  dispatch), plus an audit row `trip_loading_bypassed`.
* It lifts **only** the loading-check requirement, and only for a dispatch that asks for it explicitly
  (`emergencyBypass: true`; the screen shows a red warning and offers "Dispatch under emergency bypass" only while a window
  is in force and no current Matched check exists). Plan status, member-order eligibility, stock availability, one SALE /
  RETURN_REDISPATCH and one invoice, duplicate-dispatch protection, roles and company scoping are unchanged. It is refused
  when the plan's current check is SHORT and still applies (a counted shortage is never overridden). The generic
  order-status Dispatched stays refused.
* A trip dispatched under it is recorded `loading_evidence = EMERGENCY_BYPASS` with the window id and is shown everywhere as
  **"Loading not verified — emergency bypass"**, never as Matched or confirmed.

## 16. Wording when no check is current (owner preview finding, 2026-10-22)
* A plan that has **never** had a check: badge "Loading not checked"; reason "Confirm loaded quantities first: no loading
  check has been recorded for this plan."
* A plan whose earlier checks are all superseded (e.g. after Reopen to Draft → Mark as Planned) and stay in history:
  badge "No current valid check"; reason "No current valid loading check. Confirm loaded quantities again before
  dispatch." The dispatch review shows the reason itself (no doubled "No current Matched loading check: …" prefix), and
  the emergency-bypass note starts with the reason. Wording only: what is valid, and every check at dispatch, is unchanged.
