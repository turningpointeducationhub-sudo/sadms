# P3 — Backend convergence (new code, all new routes still OFF)

**Purpose.** Brings production's backend files to the tested local versions so P4–P6 can each be a one-route change. Ships the re-planning **foundation**. **No new mutation route is registered**, and every capability reports `false`, so no new control can appear.

**Baseline to verify before ANY package** (production 2026-09-21): `src/` = 67 files unchanged since the assessed 7G3 baseline; `src/routes.php` sha256 `f3b5dbf85a6b1749a3883f4d731ec537c7a22453185a12feba0447579e5e8414`; live `public_html/index.html` = 7G4 `115955ce77b6b5828b6aa8525db4a63cf5f2216c7b951d8d960ccc6b0935afda`. If any differs, STOP and re-baseline (a package is only valid against the baseline it was built from).

**2026-09-23 note — `OrderService.php` partially superseded, read alongside `P9_document_history/MANIFEST.md`.**
`OrderService::raiseInvoice()` (protected file) gained one further addition after this package: a call to
`DocumentSellerSnapshot::captureAtIssue()`, inside the same already-open transaction. P9 ships this file's
current, final state (`patches/Domain__OrderService.php.diff_from_P3` there shows exactly the addition) and
must be deployed strictly after this package.

**⚠ 2026-09-25 — DO NOT DEPLOY this package's `VehiclePlanSummaryController.php` (`c019b771…`).** P3 is live and
this controller has since been superseded three times (P10 → layout change → export fixes). The live/shared
baseline is `86d40235…` (`INTEGRATED_SOURCE_BASELINE.md`). Any re-run of this package must skip that file.
The checksums and file list below are kept unchanged as historical release evidence.

**2026-09-23 note — `VehiclePlanSummaryController.php` also superseded, read alongside
`P10_vps_client_report/MANIFEST.md`.** This file gained the Order Details → Client Report feature (one
additive `oi.product_id` in the existing item query, plus new methods; 578 insertions, 1 deletion). P10
ships this file's current, final state and must be deployed strictly after this package — and, unlike P9,
strictly after P1/P4/P5/P6 too (see P10's own manifest for why it must go last, not just after P3).

## Dependencies
**P2 applied** (the new code reads release-state columns and the new tables) and **P1's frontend live** (capability-aware gates; without them the new reconciliation keys would show three dead buttons). Nothing else.

**2026-09-24 correction.** P1's *backend* is live on production; its *frontend* deliberately is not — the
accepted plan keeps the current 7G4 frontend in service through P3 (and P7/P9/P8/P4/P5/P6), with a single
combined cutover at P10 (see `.release-audit/FRONTEND_CUTOVER_ASSESSMENT_2026-09-24.md` and
`DEPLOYMENT_LOG.md`'s P1 entry). Investigated directly: the live 7G4 bundle does NOT show "three dead
buttons" the way this line assumed — it already has an (older, pre-capability-registry) mutation hook for
`close-remaining`, gated by a data-shape heuristic rather than the `capabilities` map. Once P3 deploys (its
own response fields, e.g. `activeVehiclePlanId`, becoming present), that old heuristic may show the button as
active before P4/P5/P6 exist — clicking it gets a clean 404 (the route doesn't exist yet), not a dead/greyed
button and not a data-safety issue. This is the accepted, documented, bounded UX limitation for this window,
not a blocker to P3.

## Inventory (`files/src/…`; unified diffs vs production in `patches/`)
| File | sha256 | Role |
|---|---|---|
| `src/Domain/DeliveryItemProgressService.php` | `a305929a8a1b…` | closure-aware progress (additive, 0 removed lines) |
| `src/Domain/DeliveryReconciliationService.php` | `304dad071d97…` | reads M2/M4 tables; adds `capabilities`; closeRemaining() |
| `src/Domain/DriverPortalService.php` | `30ac0d520a66…` | driver delivery path: per-trip caps (7E3F), closure-aware limits |
| `src/Domain/OrderService.php` | `ed0ebff6f64d…` | CANCELLATION GUARD (2026-09-22, owner-authorized) — see the dedicated section below |
| `src/Domain/PodEvidenceService.php` | `6e7400b5e1b9…` | small 7E3D change |
| `src/Domain/Stock.php` | `d3ed8472a5a5…` | new stock primitives (unused until P5/P6) |
| `src/Domain/VehiclePlanService.php` | `41f68a535211…` | plan create/add/dispatch: writes item snapshots (M1), release/re-plan logic (dormant), dispatch stock re-consumption |
| `src/Http/Controllers/DeliveryReconciliationController.php` | `c7e789453778…` | adds closeRemaining() (unrouted until P4) |
| `src/Http/Controllers/VehiclePlanController.php` | `098e0528f349…` | eligible-orders/detail gain planning/remaining fields |
| `src/Http/Controllers/VehiclePlanSummaryController.php` | `c019b771eaba…` | summary gains planned-trip totals |
| `src/Domain/DeliveryReturnService.php` | `870c4bc49540…` | NEW file (not on production) |
| `src/Domain/RemainingQuantityService.php` | `849deaae6ad0…` | NEW file (not on production) |
| `src/Domain/RetailerExposure.php` | `8e301b1c8c73…` | NEW file (not on production) |
| `src/Domain/VehiclePlanSnapshotReadService.php` | `f8b099351bea…` | NEW file (not on production) |
| `src/Http/Controllers/DeliveryReturnController.php` | `3cc202bee1a9…` | NEW file (not on production) |
| `src/Support/Capabilities.php` | `e854d6260214…` | NEW file (not on production) |

`routes.php` is **not** part of this package (no route change). The staged final tree (production + P1 + P3 + P4–P6 routes) was compared file-by-file with the tested local tree: **73/73 identical**.

## What changes for live users (be explicit)
* Driver detail now returns real `thisTrip*` fields and enforces the per-trip cap (7G4's frontend already renders them; against production they were previously synthesised). Behaviour for ordinary first-time trips is numerically identical (trip planned == ordered).
* Building/adding orders to a plan now writes item snapshot rows to `vehicle_plan_order_items` (M1).
* Eligible-orders / plan detail / summary responses gain additive fields.
* Reconciliation response gains keys + `capabilities` (all false).
* Orders **OUT_FOR_DELIVERY are still not plannable** in P3: the re-plan branch requires a release row, and no release route exists until P6.

## OrderService cancellation guard (2026-09-22, owner-authorized; protected file)

**Why this is here, and only here.** The guard reads `delivery_event_items`, `delivery_rejection_returns` (M4) and
`partial_delivery_closures` for the order being cancelled. `delivery_rejection_returns` does not exist on production
until M4 (part of P2) is applied, and no currently-deployed backend can ever write a `delivery_event_items` row for a
real order (that capability is P3's own `writeQuantityAwareDelivery()`), so the bug this closes is not reachable on
production today — it first becomes reachable the moment P3 goes live, which is also the first moment this fix needs
to be live. P3 already requires P2 applied, so the table this guard reads is guaranteed to exist by the time this
code runs. No new dependency was added to P3 for this — it was already exactly right.

**The defect.** `restoreStock()` (unchanged, not part of this diff) always credits the FULL ordered quantity back
on cancellation. That is only correct when nothing has happened to the dispatched stock since. Reachable today only
after P3 is live: a partly delivered order stays OUT_FOR_DELIVERY (still cancellable per the state machine);
cancelling it restored the full ordered quantity regardless of what was actually delivered, and — once P5/P4 are
also live — on top of whatever a return or closure had already resolved (double count).

**The fix.** One new guarded branch in `OrderService::transition()`, scoped to `CANCELLED` from `DISPATCHED`/
`OUT_FOR_DELIVERY` (the exact condition `restoreStock()` itself is already scoped by). It refuses the transition
(`HttpException::conflict`, 409) whenever ANY of these hold for the order: `SUM(delivery_event_items.delivered_qty) >
0` (customer already has some of it); an unreversed `delivery_rejection_returns` row (a rejected quantity was
already resolved — restocked or written off, either way `restoreStock()`'s assumption is wrong); an unreversed
`partial_delivery_closures` row (a remainder was formally written off as undeliverable). All three checks use
`reversed_at IS NULL`, the identical convention the pre-existing payment-reversal check just above it already uses.
The refusal message names both supported workflows: *"Part of this order has already been delivered, returned or
closed. Use Close remaining quantity or Receive return to resolve what is left, instead of cancelling the order."*
Enforced entirely on the backend (the check is inside `OrderService::transition()` itself, not a controller-level
or frontend-only gate) — any caller of `transition()`, present or future, gets it.

**Legacy evidence considered and found not to need a separate check.** Every currently-deployed Driver app only ever
sends the pre-quantity-aware ("legacy") request. That path is all-or-nothing: it moves the order straight from
DISPATCHED/OUT_FOR_DELIVERY to DELIVERED in the same transaction (a status `OrderStatus::TRANSITIONS` never allows
back to CANCELLED), or leaves a FAILED `delivery_events` row that writes no `delivery_event_items` at all. So the
legacy path can never leave behind the state this guard needs to catch — confirmed by test (§9 below), not assumed.

**Race safety.** Every writer of the three tables this guard reads — this method, `DriverPortalService::deliverOrder()`,
`DeliveryReturnService::receiveReturn()`, `DeliveryReconciliationService::closeRemaining()` — locks the SAME `orders`
row (`Database::lockRow()`) before touching anything else, and always did (pre-existing, unmodified in all four). A
concurrent cancel and a concurrent delivery/return/closure therefore always serialize on that lock; whichever
transaction commits first is what every other transaction observes. Proven under REAL concurrency, not by source
inspection alone — see the concurrency test below.

**Tests — `apps/api-php/test_order_cancel_guard.php` (deterministic, 10/10 PASS) and
`apps/api-php/test_order_cancel_guard_concurrency.php` (real concurrent processes/HTTP, 3/3 PASS, run repeatedly
[8+ runs] with a stable result):**
1. Ordinary cancellation (PENDING, and DISPATCHED with nothing delivered/returned/closed) still works — full
   restore is correct there and remains unchanged.
2. Partial delivery: cancellation refused; a full before/after snapshot (stock, status, `order_status_history`
   count, unreversed payment total) is asserted byte-identical across the refusal — nothing partially applied.
3. Precision check: fully rejected (0 delivered) with **no** return recorded yet still cancels normally — the
   guard does not over-block a case `restoreStock()` is actually correct for.
4. A return record alone (0 delivered) blocks cancellation — isolates the return-side check from the delivered-qty
   check.
5. A closure record blocks cancellation.
6. A **reversed** return/closure does **not** block (matches the existing payment-check convention exactly).
7. The legacy whole-order path reaches DELIVERED and writes zero `delivery_event_items` rows — confirms by
   assertion, not assumption, that it can never produce the state this guard blocks.
8. Real concurrency (two genuinely separate OS processes/HTTP, `php -S` + `proc_open`, mirroring
   `test_delivery6b_safety_concurrency.php` scenario 4D exactly): Admin-cancel vs Driver-partial-delivery on the
   same order, both the natural ordering AND (with a measured, deliberate head start proving the branch is not
   dead code) the reverse ordering — in every case exactly one side wins, the loser is cleanly refused (409/404,
   never a partial effect), and stock moves exactly once. A second race proves two duplicate concurrent cancel
   attempts on the same order also produce exactly one effect, never two.

## Retailer credit-exposure gate (2026-09-22, owner-authorized; protected file) — `Domain/RetailerExposure.php` (new) + `OrderService.php:180-197`

**The confirmed defect this closes.** `OrderService::create()`'s credit-limit check compared `retailers.outstanding_amount`
— a lifetime, never-decreasing total of DELIVERED value (`addOutstanding()`/`creditDeliveredQuantities()` below) — directly
against `credit_limit`. A retailer who had paid every order they were ever delivered in full could still be refused a new
one, because nothing about paying reduces that column. Full investigation, evidence and classification:
`RETAILER_BALANCE_FINDING.md`.

**The calculation — CORRECTED SAME DAY (2026-09-22), per order, floored per order, then summed** (`RetailerExposure.php`'s
own docblock has the full account; verified, not assumed, against every relevant write path):

    exposure(retailer) = Σ over each of the retailer's orders o: GREATEST(creditedValue(o) − orders.paid_amount(o), 0)

**A first version of this class computed `GREATEST(outstanding_amount − Σ ALL active payments, 0)` once at the retailer
level — found wrong the same day, before being accepted, and replaced before this package's contents were finalized.**
`PaymentService::create()` allows a payment up to an order's full `total_amount` from APPROVED onward — well before its
delivered outcome is known — so a retailer can legitimately pay one order in full in advance and have THAT order's
delivered value later come up short (closed/credit-noted for the remainder). Reproduced with the real handlers
(`test_retailer_exposure.php` checks 11–13): order A paid ₹1,000 in full on dispatch, delivered only ₹600 (the other ₹400
closed+credit-noted); order B delivered ₹400 in full, genuinely unpaid. The retailer-level formula summed to
`1000 outstanding − 1000 paid = 0`, silently letting order A's excess offset order B's real, separate ₹400 debt — a
direct violation of "no automatic cross-order allocation." The bug did not need a closure or credit note: an advance
payment alone, with the remainder still genuinely pending, reproduced it too (check 12).

The per-order floor fixes this structurally: order A's own term is `GREATEST(600 − 1000, 0) = 0` (its excess stays real
and visible in `payments`, but can never reduce anything else); order B's own term is `GREATEST(400 − 0, 0) = 400`; the
sum is the correct 400. No advance ever offsets a *different* order's debt, at any point in the paying order's own
lifecycle (checked immediately after payment, before delivery is even known — check 13), closure or credit note or not.

`creditedValue(order)` is computed fresh from the same delivered-value/rounding semantics `creditDeliveredQuantities()`
itself already uses (never re-invented): `OrderService::transition()`'s `$skipDeliveredFinancials` flag makes the two
writers of `outstanding_amount` strictly mutually exclusive per order (a legacy whole-order delivery writes NO
`delivery_event_items` at all and credits the full `total_amount`; a quantity-aware delivery credits incrementally via
`delivery_event_items`, whose per-attempt deltas telescope exactly to the SAME total recomputing the formula once from
the item's final cumulative delivered quantity — `SUM(delivery_event_items.delivered_qty)`, the identical figure
`DeliveryItemProgressService::forOrderItems()` already trusts — reproduces, with zero rounding drift). `paidValue(order)`
is `orders.paid_amount` — the transactionally-maintained cache `PaymentService::syncOrderCache()` writes inside the same
transaction as every payment create/reverse, so always in sync, and per-order-scoped by construction. Legacy orders (no
`delivery_event_items` history) fit without any invented allocation: DELIVERED → `total_amount`; anything earlier → 0.

Credit notes remain deliberately excluded from the subtraction, for the reason already established:
`DeliveryReconciliationService::closeRemaining()` computes `remaining = ordered − delivered − closed` and requires
`closeQty <= remaining`; `CreditNoteService::issue()` requires the cumulative issued quantity to stay `<= closedQty`. A
credit note can therefore only ever apply to quantity that was **never** added to `outstanding_amount` in the first
place — subtracting it again would double-credit the retailer for value never charged to them. Cancellation needs no
special case either: the 2026-09-22 cancellation guard already refuses to cancel an order with any delivered/returned/
closed evidence, and the pre-existing payment-reversal guard already refuses to cancel one with an active payment — a
cancelled order therefore has `creditedValue = 0` and `paidValue = 0`, contributing exactly 0 to the sum either way.

Query shape: exactly THREE queries regardless of order/retailer count (orders; their order_items; `SUM(delivered_qty)
GROUP BY order_item_id` over `delivery_event_items`) — never a multi-row JOIN across those tables in one statement, so
there is no one-to-many fan-out to double-count through. All tenant-scoped; the batched form additionally constrained to
the caller-supplied, already-tenant-scoped retailer id set.

**Where it now reads from, replacing three places that read the raw column as if it were live debt:**
* `OrderService::create()`'s credit-limit gate (`OrderService.php:176-201`) — the actual decision.
* `RetailerController::present()`/`index()`/`options()` — new `creditExposure` field (batched via
  `RetailerExposure::forRetailers()`, a fixed 3-query batch regardless of page size, never N+1) — shipped in **P8**, not
  here (see that package's manifest); `RetailerExposure.php` itself ships here because `OrderService.php`'s own gate
  needs it the moment P3 is live, before P8 exists.
* `DashboardController::myOrders()` — new `exposure` key; `available`/`usedPercent` now computed from it — also **P8**.
  **Correction, same day:** the frontend (`RetailerDashboard.tsx`) no longer falls back from `credit.exposure` to
  `credit.outstanding` anywhere — an earlier version fell back for the hint text only, leaving `available`/`usedPercent`
  unguarded on a pre-fix backend (they are present there, but computed the OLD wrong way). The whole card now shows an
  explicit "Not available yet" state when `exposure` is absent, never the old figures, never NaN, never invented zero
  debt. See P8's own manifest for the full account and `test/RetailerDashboard.creditHint.test.tsx` (6/6, both an older
  and the P8 backend response shape, side by side).

**`retailers.outstanding_amount` itself is untouched** — same two writers, same values, no backfill, no rewritten
semantics; confirmed directly in the closure/credit-note test below.

**Tests — `apps/api-php/test_retailer_exposure.php` (17/17 PASS on local MySQL AND on PHP 8.2.33 + MariaDB 11.8.9), run
against a full production-structure database (the vehicle-planning suite's own hand-maintained stub schemas have no
`retailer_price`/`unit_id`/`tax_rate_id` on `products`, so `OrderService::create()`'s real pricing cannot run against
them) — every scenario through the real `OrderService::create()`/`transition()`, `PaymentService`,
`DeliveryReconciliationService::closeRemaining()`, `CreditNoteService::issue()`:**
1. A fully-paid retailer (delivered + paid in full) can now place a new order that the OLD formula would have refused.
2. Genuine, unpaid debt still refuses correctly; a reversed payment goes back to refusing correctly too.
3. A partial payment leaves exposure at exactly the remainder.
4. **The double-deduction proof** (distinct from the cross-order counterexample below): 10 ordered, 6 delivered
   (credited), 2 closed, 2 left genuinely still pending — exposure is 600 after delivery, still 600 after the closure,
   still 600 after a credit note for the closed 2 is issued (a naive `invoice − creditNotes` calculation would show 800,
   wrongly counting the still-pending 2 as owed), and 0 once the true remainder (600) is paid.
5. Two orders, EXACTLY paid (no excess): the OTHER order's contribution is unaffected.
5b. Overpaying a SINGLE order beyond its own total is refused outright by `PaymentService::create()`.
6. Three orders, multiple payments each, one credit note: matches an independently-computed shadow total exactly, then a
   third by-hand figure — catching any join-fanout double-count definitively.
7. `credit_limit = 0` (unlimited, 972/972 retailers in production today) still accepts unconditionally, unchanged.
8. Cross-tenant/cross-retailer isolation.
9. A refused order leaves zero new order rows, zero audit rows, zero stock movement.
10. The batched form (`forRetailers()`) agrees exactly with the single form (`forRetailer()`).
11. **THE CROSS-ORDER COUNTEREXAMPLE, through closure + credit note**: order A paid ₹1,000 in full, delivered ₹600
    (closed+credit-noted for ₹400); order B delivered ₹400, unpaid. Exposure is 400 (order A's excess never reallocates)
    — the ORIGINAL (retailer-level) formula gave 0 here.
12. The SAME counterexample reproduces with **no closure and no credit note at all** — an advance payment alone is
    enough; the bug (and the fix) do not depend on that workflow.
13. An advance payment cannot offset a different order's debt **at any point** in its own lifecycle — checked
    immediately after payment, before delivery is even known.
14. The counterexample reaches the actual credit-limit **gate**, not just the helper: a tight limit correctly refuses a
    new order that the OLD formula would have wrongly accepted.

## Verification — kept separate
* **Local (done), on the production stack — MariaDB 11.8.9 + PHP 8.2.33, 2026-09-22 re-run:** full standalone backend suite 65 files / 1248 assertions / 0 failures (includes the chained acceptance suite, `test_stock_movement_types.php`, `test_order_cancel_guard.php`, and `test_retailer_exposure.php`, now 17 checks); the dedicated concurrency file (excluded from the standalone batch by convention, run separately like every other `*_concurrency.php` file) 3/3 PASS, repeated 8+ times, stable; `php -l` clean on all 75 files (73 + `OrderService.php` + `RetailerExposure.php`, new).
* **Mocked browser (done):** 192/192 driver + plan-create matrix and Order Detail gate combinations against the built frontend.
* **Production read-only at deploy:** `php -l`, hashes, routes unchanged (`routes.php` sha still `f3b5dbf8…`), unauthenticated probes unchanged (401/404 pattern), the 3 unreleased routes still 404.
* **Authenticated production QA (OWNER):** driver dashboard + open the dispatched trip + Delivered form shows sensible quantities (do **not** confirm a delivery); Vehicle Plans list/detail; Create Vehicle Plan renders. After the **first real plan** is created, read-only SQL: one `vehicle_plan_order_items` row set exists for it. No synthetic plan.

## Intermediate-state evidence (the state after P3 and before P4–P6) — `RECOVERY_MATRIX.md`, real-data restore, PHP 8.2 + MariaDB 11.8.9
* Same scenarios run on the production tree and on the P3 tree: **112 normalised business facts identical** (orders, statuses, stock, movements, invoices, balances, delivery events, plan states) except **+6 `vehicle_plan_order_items` rows**.
* **36 endpoints compared: additive keys only**, none removed, no existing value changed; capability keys all `false`.
* **47 of 47 real in-flight driver items** carry the values the 7G4 frontend already computes as fallback.
* P3 is **not** a no-op: it replaces 9 delivery/dispatch service/controller files (per-trip cap enforcement, snapshot writes, new response fields). Ordinary first-time trips are numerically identical (tested).

## Rollback — three questions
* **Disable future access:** nothing new is reachable (no route added; capabilities `false`).
* **Restore compatible code:** restore the 10 replaced files from backup (9 vehicle-planning files + `OrderService.php`, which now also carries the cancellation guard and the credit-exposure gate); delete the 6 new files (5 vehicle-planning + `RetailerExposure.php`). **Verified:** after the P3 code created a plan (snapshot rows), the *baseline* code read it, removed an order, cancelled, re-planned the order, planned→packed→dispatched, the driver delivered and the plan completed — all OK; P3 code then read both plans and ran another full trip — order DELIVERED, exactly one invoice, delivered == ordered. Rolling `OrderService.php` back below P3 also removes the cancellation guard and the credit-exposure gate — the same over-restore and over-refusal defects return until P3 is re-applied; **P8 must never be deployed while P3 is rolled back** (its `creditExposure` field would read `RetailerExposure`, which would no longer exist). **The same is true of P9**: rolling `OrderService.php` back to (or below) this package's own version also removes P9's `DocumentSellerSnapshot::captureAtIssue()` call — a NEW invoice raised while rolled back would get no snapshot at all, and P9's own gate would then (correctly) refuse the next company-settings save until a fresh backfill run covers it; if P9 is live, restore P9's copy of `OrderService.php` (not this package's), never this package's own, and see P9's manifest's own Rollback section for what "after real snapshot rows exist" actually permits. **Likewise for P10 and `VehiclePlanSummaryController.php`**: if P10 is live, restoring this package's own copy of that file removes the Order Details/Client Report routes' underlying methods entirely — if the two routes in `routes.php` are not also removed, they would call methods that no longer exist. Restore P10's copy (not this package's) if P10 is live, or remove both.
* **Business data already written:** snapshot rows in `vehicle_plan_order_items`; baseline code ignores them; every new-table FK is RESTRICT and the baseline application never hard-deletes their parents, so they do not obstruct it. *Limitation:* a manual bulk hard-delete of plans/orders would be blocked by those FKs, and the M1 rollback is refused from the first plan on. Risk: **medium** — core delivery/dispatch files; do it in a low-traffic window, never while a driver is mid-delivery.
