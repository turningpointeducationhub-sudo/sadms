# Phase 7E — Admin Reconciliation, Remaining Quantity Closure & Re-Planning: Pre-Implementation Audit & Design

Audit + design only. No code, schema, or production changes were made in
this phase.

## 1. Current Admin visibility (audited, code-grounded)

- **Admin order list** (`OrderController::index()`): full `orders.*` row +
  `balance`/`retailer{}`/`salesExecutive{}` + (SUPER_ADMIN only)
  order-level `podStatus`. **No** `deliveryProgress`, **no** item-level
  quantity of any kind.
- **Admin order detail** (`OrderController::show()`): same base +
  `allowedTransitions`, `statusHistory`, single `podStatus`, and
  `items` = `SELECT * FROM order_items WHERE order_id = :id` — the
  original ordered-quantity row only, zero join to `delivery_event_items`.
- **POD viewer** (`PodEvidenceService::buildOrderPodResponse()`) — already
  returns **every** `delivery_events` row for the order (not just the
  latest) in `events[]`, and every `pod_evidence` row already carries its
  own exact owning `eventId`. **This already satisfies "no latest-POD
  guessing" structurally** — no redesign needed for multi-attempt POD
  display, only item-quantity data needs to be added alongside it.
  **Found and worth fixing in 7E**: the method's top-level
  `podStatus`/exception convenience fields are derived from the **first**
  `DELIVERED` row found (a comment there still says "at most one DELIVERED
  row per order" — true before Phase 7C, **false now**). Not a crash, but
  a real staleness bug exposed by repeat-attempt capability; in scope to
  fix in 7E1 since `buildOrderPodResponse()` is not on the protected
  stage/finalize/storage list.
- **Vehicle plan detail** (`VehiclePlanService::detail()`): its own
  `deliveryProgress` is a **plan-level tally** built from the older,
  separate Phase 6C `DeliveryProgressClassifier` (order-status +
  latest-event-type based) — deliberately distinct from Phase 7B's
  quantity-based `DeliveryItemProgressService`. Zero item-level quantity
  here either.
- **Frontend**: `PodEvidenceViewer.tsx` already maps over `data.events`
  (every attempt, not one) — the Admin frontend already has multi-attempt
  rendering capability, it simply has no per-item quantity data to render
  yet.
- **Confirmed via direct grep**: zero files outside
  `DriverPortalService.php`/`DeliveryItemProgressService.php` reference
  `delivery_event_items` anywhere. Admin has **no** visibility into it
  today, at any layer.

**Recommendation**: extend existing endpoints (order detail, POD-evidence
endpoints) rather than add a wholly new reconciliation endpoint — the read
shapes already exist and are already close to what's needed; a new
batched, read-only method (mirroring `DriverPortalService::itemsByOrder()`'s
own N+1-avoiding pattern) added to `DeliveryItemProgressService` or a
sibling read class is the right level of change, not a new controller.

## 2. Admin reconciliation view — design

**Per order item**: product, SKU, ordered qty, cumulative delivered qty,
remaining qty, cumulative rejected qty (informational — see section 3 for
why this is distinct from remaining), current unresolved
PENDING_RETURN/RETURN_CONFIRMED/WRITTEN_OFF quantity breakdown, delivery
progress (existing 7B field).

**Per attempt** (one row per `delivery_events`, reusing the POD viewer's
existing `events[]` shape verbatim, extended with its own
`delivery_event_items` rows): timestamp, driver, vehicle plan (already
available via `delivery_events.vehicle_plan_id`), event type, per-item
delivered/rejected qty, rejection reason, return_status, POD (exact
`eventId` correlation, already correct), recipient, notes.

**Repeated rejection attempts** appear as additional rows in the same
per-attempt list, in chronological order — no collapsing, no
"latest-only" view. This is already how `events[]` renders today; 7E only
adds the item-quantity breakdown alongside each existing event row.

## 3. "Remaining quantity" — precise definition

```
remaining = order_items.quantity
            - SUM(delivery_event_items.delivered_qty)
            - SUM(partial_delivery_closures.closed_qty)   [new, section 4]
```

`rejected_qty` alone never reduces remaining (unchanged from 7A/7B/7C).
**Confirmed via fresh audit of `2026_09_10_partial_delivery_foundation.sql`**:
`delivery_event_items` has no closure-capable field today (exact column
list re-verified: id, tenant_id, delivery_event_id, order_item_id,
ordered_qty, delivered_qty, rejected_qty, rejection_reason, return_status,
created_at) — nor does any other migration. New schema is required
(section 24).

## 4. Permanent closure model

**Option A (add `closed_qty` to `delivery_event_items`) — rejected.**
Every `delivery_event_items` row is scoped to a `delivery_events` parent,
whose schema requires `vehicle_plan_id`/`vehicle_plan_stop_id`/
`recorded_by_driver_id` all `NOT NULL` — an Admin desk decision has none
of these. Shoehorning closure into this table means fabricating a
synthetic delivery event with no real driver/plan/stop, violating both
the schema's constraints and the table's entire semantic model (driver-
recorded attempts only).

**Option B (separate `partial_delivery_closures` table) — recommended.**
Cleanly separates two different *kinds* of fact: "what a driver recorded
during an attempt" vs. "what an administrator decided about the
remainder." Append-only, mirroring the closest existing precedent in this
codebase — **`stock_movements`** (pure insert-only ledger, confirmed via
audit; `payments.reverse()` is the *other* existing pattern, an
UPDATE-in-place reversal flag, which is structurally the opposite of
append-only and not the right model here). Worth stating explicitly: this
is a **locally-precedented, not universally-used** convention in this
codebase — both patterns exist for different reasons, and closure
deliberately follows the ledger one because a commercial quantity
decision, like a stock movement, should never be silently overwritten.

**Reversibility**: irreversible through the normal UI, per your stated
preference — confirmed compatible with this codebase's own conventions
(the stock-ledger precedent never updates a prior row either). **Open
gap, explicitly not resolved here**: no compensating-record *mechanism*
(e.g. a `voided_at`/reversal row referencing an earlier closure) is
designed or built in 7E — if a genuine correction is ever needed, it
requires a manual, audited, out-of-band fix until a future phase
purpose-builds one. Flagged as an open decision (see FINAL RETURN), not
silently deferred.

## 5. Closure validation

Per item: `closedQty > 0`; `closedQty <= remaining`, where `remaining` is
recomputed **fresh, under lock** (the exact same `orders`-row
`Database::lockRow()` a delivery attempt already takes) immediately
before insert — never from a stale pre-lock read. Two concurrent
closures, or a closure racing a driver delivery, are both serialized by
this single lock (section 20). Idempotency (own key/fingerprint,
section 19) additionally guards a literal double-submit of the identical
request from double-counting.

## 6. Order status after closure — critical decision

**Example**: ordered 10, delivered 6, closed 4.

**Option A (move to DELIVERED once delivered+closed==ordered) — rejected.**
Mechanically achievable (reuses `transition(..., 'DELIVERED', ...,
skipDeliveredFinancials: true)`, exactly like 7C's own full-completion
path), but semantically wrong: `DELIVERED` has meant, throughout this
entire engagement and every existing consumer of `orders.status`
(dashboards, reports, Tally-mapping considerations, `PaymentService`'s
own amount comparisons), **100% of ordered quantity was actually handed
over**. A permanently-closed remainder was, by definition, never
delivered. Silently redefining `DELIVERED`'s meaning at this point in the
system's life is exactly the kind of semantic drift this whole engagement
has consistently avoided.

**Option C (keep OUT_FOR_DELIVERY, use a derived resolution state) —
recommended.** `orders.status` never changes as a result of closure —
`DELIVERED` keeps meaning exactly what it has always meant. The order
stays `OUT_FOR_DELIVERY` indefinitely once shortfall-closed (a real,
accepted consequence — see section 7 for why this is not actually a
problem in practice).

**Option B (a new terminal status)** — rejected for the same reason
`PARTIALLY_DELIVERED` was rejected in 7A/7C: adding a new `OrderStatus`
value touches the protected transition graph and every `PERMITTED_BY_ROLE`
consumer, for a fact a derived field can represent more safely.

## 7. Derived resolution state — recommended, necessary

A **new**, separate classification, additive to (never replacing)
`DeliveryItemProgressService::deliveryProgress()`'s existing
NONE/PENDING/PARTIAL/FULL (principle #2 explicitly keeps that enum
unchanged). Values:

- **OPEN** — no delivery activity yet (mirrors deliveryProgress NONE/PENDING).
- **PARTIAL** — some delivered, real remaining quantity still open (not closed).
- **FULLY_DELIVERED** — `orders.status === 'DELIVERED'` (kept consistent
  with the real, authoritative status for the 100% case — zero closure
  rows expected or needed here).
- **CLOSED_WITH_SHORTFALL** — `remaining === 0` via closure rather than
  via delivery (`delivered < ordered`, `delivered + closed === ordered`).

This is a **new field**, computed by a new method (natural home:
alongside `deliveryProgress()` in `DeliveryItemProgressService`, or a
small sibling class) — used only by the Admin reconciliation view. Exact
precedent for two derived enums with overlapping vocabulary coexisting
safely: `podStatus` (COMPLETE/PARTIAL/MISSING/NOT_APPLICABLE) and
`deliveryProgress` (NONE/PENDING/PARTIAL/FULL) already coexist in this
codebase today, each documented as its own family.

## 8. Financial effect of closure

Closure touches **neither** `retailers.outstanding_amount` **nor**
`targets.achieved_value` — confirmed by design, not merely stated: 7C's
`creditDeliveredQuantities()` already credits *only* for actually
delivered quantity, incrementally, per attempt; closure records a
quantity that was explicitly **not** delivered, so there is nothing to
credit and nothing to reverse. No credit note is generated in 7E
(deferred to 7G, per your instruction).

**What 7G will need, persisted now**: `partial_delivery_closures`'
`order_item_id`/`closed_qty`/`created_at`/reason — sufficient for 7G to
compute the exact commercial shortfall value later using the *same*
line-total-proportional formula already proven in
`OrderService::creditDeliveredQuantities()` (`closedValue = line_total ×
closed_qty / ordered_qty`), with the same telescoping-safe math if
closure ever happens in more than one row for the same item. No
additional field is needed for this — `order_items.line_total`
(immutable) plus this new table's own `closed_qty` already fully
determine it.

## 9. Stock effect of closure

Confirmed: closure must **not** restore stock, and does not. Closure
answers a purely commercial question ("will this ever be redelivered") —
it says nothing about physical goods location. The existing
`delivery_event_items.return_status` (PENDING_RETURN/RETURN_CONFIRMED/
WRITTEN_OFF) remains the **sole** mechanism for physical-stock
disposition, entirely orthogonal to closure: an item can be
commercially-closed *and* still PENDING_RETURN, or RETURN_CONFIRMED and
*not* closed (redelivery still possible from confirmed-returned stock).
These two facts never need to agree, confirming Phase 7F's separate scope
is correctly separated.

## 10-11. Re-planning audit and recommendation

**Confirmed via fresh audit of `VehiclePlanService.php`**:

- `addOrderToPlan()`'s `ORDER_ELIGIBLE_STATUSES = ['APPROVED', 'PACKED']`
  (line 34) rejects anything else outright; its `$activeElsewhere` check
  blocks any order with a live (`removed_at IS NULL`) membership
  **anywhere**, across all plans.
- `active_order_id`/`removed_at` are cleared in exactly two places:
  `removeOrder()` (DRAFT plans only) and `cancel()` (DRAFT/PLANNED only).
  `attemptComplete()` **never** touches `vehicle_plan_orders` — confirmed
  by direct grep, not assumed.

**Minimum safe model — recommended**:

1. A new, explicit **SUPER_ADMIN** action, "Release Remaining for
   Re-plan," is the **only** way membership is ever cleared from a
   `COMPLETED` plan (a genuinely new write path — today nothing clears a
   COMPLETED plan's membership at all).
2. Preconditions, all checked fresh under lock: the order's current
   active membership's plan is `COMPLETED`; `remaining > 0` (via section
   3's formula); `deliveryProgress !== FULL`.
3. Action sets `removed_at`/clears `active_order_id` on the **existing**
   row — never deletes it (matches `removeOrder()`'s own soft-clear
   convention exactly). History fully preserved.
4. `addOrderToPlan()`'s eligibility check is extended (not replaced):
   `status IN ('APPROVED','PACKED')` **OR** (`status === 'OUT_FOR_DELIVERY'`
   AND `remaining > 0` AND no live active membership elsewhere — the
   existing `$activeElsewhere` check already covers this last part once
   #3 has cleared the prior one). A plain, never-attempted
   `OUT_FOR_DELIVERY` order (nothing delivered yet, still genuinely
   mid-trip) is correctly **never** eligible, because its own active
   membership is still live (step 1 was never run for it).
5. `active_order_id` is **only ever** cleared by this new explicit
   action for a completed plan — never automatically on completion
   itself (this is a deliberate choice, justified in section 16).

`FULL` orders remain permanently unreleasable by construction (the
`remaining > 0` precondition already excludes them) — no separate rule
needed.

## 12-13. Future plan quantity semantics and capacity

**Confirmed via fresh audit — a real, necessary gap**:
`VehiclePlanService::summary()` (capacity/utilization) and
`productLoadingSummary()`/`detail()`'s per-order fields all sum
`orders.total_weight_kg`/`total_quantity`/`total_amount` and
`order_items.quantity`/`weight_kg`/`volume_ltr` **directly**, with zero
awareness of any prior delivery. Re-planning an order with 4 of 10 kg
remaining would, unmodified, count the full original 10 kg again in the
new plan's capacity math — a real double-counting bug, not a theoretical
one.

**Minimum quantity-aware fix**: for any order_item that has **any** prior
`delivery_event_items` rows, these aggregations must use `effectiveQty =
order_items.quantity - cumulative_delivered - cumulative_closed` instead
of the raw column — via the same batched `LEFT JOIN`-style sum already
proven in `DriverPortalService::itemsByOrder()`. For an order_item with
**zero** prior rows (the overwhelmingly common case today), this
collapses to exactly today's behavior — zero regression risk for every
existing, never-partially-delivered order.

## 14-15. Dispatch and order-status behavior on re-plan

**Confirmed via fresh audit — two compounding, real gaps**:

1. `dispatchPlan()` has a **plan-level** pre-loop guard (not a
   deep-in-the-loop failure): every member order must have
   `status === 'PACKED'`, or the whole plan's dispatch is rejected
   atomically with a 409 — `OrderService::transition()`'s own
   `canTransition('OUT_FOR_DELIVERY', 'DISPATCHED')` (which would
   correctly return false) is **never reached**. A plan containing a
   re-planned `OUT_FOR_DELIVERY` order is rejected outright today.
2. `assertAggregateStockAvailable()`, called just before the transition
   loop, sums the **full original** `order_items.quantity` against live
   `products.stock_qty` — for a re-planned order this would demand the
   full original quantity be available *again*, even though that stock
   was already deducted once and never restored.

**Recommended rule — a clean, reliable signal already exists**:
`orders.dispatched_at IS NOT NULL` (set once, at first dispatch, never
cleared) distinguishes "this order has been dispatched before" with no
new column needed. Design:

- The plan-level guard gains a second branch: a member order is eligible
  for **this** plan's dispatch if `status === 'PACKED'` (existing,
  unmodified path) **OR** (`dispatched_at IS NOT NULL` AND
  `status === 'OUT_FOR_DELIVERY'` AND `remaining > 0` — a genuine
  re-dispatch).
- For a re-dispatch-branch order: **no** call to
  `OrderService::transition()` at all — no status mutation (order stays
  `OUT_FOR_DELIVERY` throughout, never regresses toward PACKED/DISPATCHED,
  which the transition graph forbids anyway), no `deductStock()`, no
  `raiseInvoice()` attempt.
- `assertAggregateStockAvailable()` **excludes** re-dispatch-branch
  order_items from its sum entirely — not "check remaining instead of
  full," but **zero** check, because the physical stock in question was
  already deducted at the original dispatch and never restored; a
  re-dispatch commits no new stock movement, so it requires no new stock
  availability proof.
- This "dispatching" a re-plan is therefore a **purely operational/
  logistics event** (which vehicle/driver/trip now carries the
  outstanding commercial obligation) — completely decoupled from every
  financial and stock consequence, which were already fully settled at
  the original dispatch and remain untouched until a future delivery
  attempt (7C, unchanged), a future stock-return confirmation (7F), or a
  future credit note (7G).

## 16. Plan completion interaction

**Recommended: release-for-replan only after the prior plan reaches
`COMPLETED`** — never before, never during.

**Why**: (1) a plan still `DISPATCHED` may still have a legitimate,
in-progress attempt to deliver the remainder on the *same* trip —
releasing membership mid-trip risks the same order being simultaneously
addable to a second, different DRAFT plan while still genuinely "in
play" on the first. (2) This matches principle #9 exactly — plan
completion (with its existing acknowledgment/snapshot model for
unresolved orders) is already the well-defined "this trip is over"
boundary; re-planning belongs strictly after it, never overlapping. (3)
It structurally eliminates any new lock interaction with
`attemptComplete()`'s own in-progress order-locking loop — release-for-
replan only ever acts on a plan whose completion transaction has long
since committed, so no race with completion itself is possible by
construction.

## 17. Permissions

**SUPER_ADMIN only** for both "release remaining for re-plan" and
"permanent closure" — confirmed matches the codebase's own consistent
convention (`Auth::requireRole('SUPER_ADMIN')` as the controller method's
first line; closest direct precedent is `PaymentController::reverse()`,
another sensitive, hard-to-reverse financial-adjacent action gated
identically). Read-only reconciliation visibility: recommend SUPER_ADMIN
only initially too, matching how `podStatus` is already gated in
`OrderController::index()` today — a minimal, consistent surface, easy to
widen later if genuinely needed. **Godown** never gets commercial
closure authority (its role has always been physical-stock/warehouse
operations only, never order/commercial status, throughout this
engagement). **Driver** never closes quantity (already strictly true,
no change needed).

## 18. Audit trail

**Recommend both**, per your own framing, but differently scoped:

- **Closure**: dedicated `partial_delivery_closures` row (queryable,
  quantity-bearing, the actual source of truth) **plus** an
  `Audit::record()` call (confirmed via audit: `Audit::record(action,
  entityType, entityId, description, ?array $changes)` — has a real
  structured JSON `changes` column, not free-text-only) for the generic,
  cross-entity audit log every other sensitive action in this codebase
  already appears in.
- **Release-for-replan**: `Audit::record()` alone is sufficient — this
  action doesn't create a new persistent *quantity* fact the way closure
  does; the `vehicle_plan_orders` row's own `removed_at` timestamp is
  already the durable record of *when*, and `Audit::record()`'s
  `changes` JSON (previous plan id, order id, actor) covers *why/who*.

## 19. Idempotency

**Closure**: needs the full three-function pattern
(`buildFingerprint`/`findIdempotentEvent`/`assertFingerprintMatches`),
confirmed duplicated per-service in this codebase (no shared trait
exists) — a fresh copy, plus `idempotency_key`/`request_fingerprint`
columns and a `UNIQUE(tenant_id, idempotency_key)` constraint on
`partial_delivery_closures` itself, exactly mirroring `delivery_events`'
own shape. Same key + changed qty/reason → fingerprint mismatch → 409,
identical semantics to the Driver delivery contract.

**Release-for-replan**: recommend **no** dedicated idempotency-key
system — this is a one-time state flip (`removed_at` NULL → set),
naturally idempotent by checking current state fresh under lock before
acting (matches `removeOrder()`/`cancel()`'s own existing convention,
neither of which has an idempotency-key system either — that pattern
exists specifically for the Driver's unreliable-mobile-network retry
scenario, which doesn't apply the same way to an Admin's browser
session). A second identical request simply finds the membership already
released and returns the current state as a no-op success.

## 20. Concurrency and lock order

Reuses the established `plan → order` lock order throughout — no new
lock primitive, no new lock *type*.

- **(A) Driver delivers while Admin closes**: both take the same
  `orders`-row `Database::lockRow()` before reading cumulative state —
  whichever commits first, the other observes it before deciding.
- **(B) Two concurrent closures**: same lock serializes them; the second
  re-reads post-first-commit remaining before validating its own
  `closedQty`.
- **(C) Plan completion racing release-for-replan**: structurally
  excluded by precondition (section 16) — release only ever acts on an
  already-`COMPLETED` plan.
- **(D) Release racing a concurrent `addOrderToPlan()` for the same
  order on a different new plan**: release-for-replan should lock the
  `orders` row (not only the plan row) before clearing membership; **a
  related, necessary change**: `addOrderToPlan()`'s own `$activeElsewhere`
  check is currently a plain unlocked `SELECT` — for this race to be
  fully closed from both sides (not just the release side), `addOrderToPlan()`
  should also take the order-row lock before its eligibility check, in
  7E2/7E3's own implementation. Flagged as a required related change, not
  a deferred one.
- **(E) Re-plan dispatch racing old-plan operations**: excluded by
  construction — the old plan is `COMPLETED` (terminal, no further
  order-status-changing operation is possible on it), so nothing remains
  to race.

## 21. POD and attempt history

Reuse `adminEvidenceForOrderOnly()`/`buildOrderPodResponse()` as-is for
attempt/POD display — already correctly scoped per `delivery_event_id`,
already returns every attempt (section 1). The one required fix: replace
the "first DELIVERED row" derivation for the top-level convenience
fields with either the **latest** attempt's values, or drop the
top-level convenience fields entirely now that `events[]` already carries
each attempt's own exception state independently — recommend the latter
(simpler, and avoids a second "which one wins" rule to maintain).

## 22. Legacy compatibility

Consistent with every prior 7A-7D finding: old `DELIVERED` orders with
zero `delivery_event_items` rows continue to read correctly — the new
resolution-state field applies the same "zero rows + `DELIVERED` status
→ `FULLY_DELIVERED`" rule `deliveryProgress` already established for
`FULL`. No backfill, ever. 7E's own migration is purely additive (one new
table) — no existing plan/order row is touched by it.

## 23. Proposed implementation split — recommended as proposed

1. **7E1** — schema (`partial_delivery_closures`) + Admin read-only
   reconciliation (extend order-detail/POD-evidence reads, fix the stale
   first-DELIVERED-row bug, add the new resolution-state derivation).
   Lowest risk: pure additive schema + read-only code.
2. **7E2** — release-for-replan backend (new SUPER_ADMIN action, the new
   membership-clearing write path, `addOrderToPlan()`'s eligibility
   extension, the section 20(D) lock addition).
3. **7E3** — quantity-aware re-plan capacity/dispatch safety
   (`summary()`/`productLoadingSummary()`/`detail()` aggregation fix;
   `dispatchPlan()`'s branching guard + `assertAggregateStockAvailable()`
   exclusion + skip-transition logic). **Highest risk** of the five —
   touches dispatch-time financial/stock-adjacent logic directly;
   recommend its own dedicated audit-before-implement pass and heavier
   manual QA, mirroring how Phase 7C's own financial-timing decision was
   handled.
4. **7E4** — permanent closure backend (new closure write path,
   under-lock cumulative validation, idempotency).
5. **7E5** — Admin UI/actions (reconciliation view, closure action,
   release-for-replan action).

This ordering means every phase up to and including 7E2 ships with zero
new financial/stock risk; 7E3 is isolated and flagged for extra scrutiny
before it ships; 7E4/7E5 build on a by-then-proven foundation.

## 24. Schema proposal (design only — no migration created)

```sql
CREATE TABLE IF NOT EXISTS partial_delivery_closures (
  id                        CHAR(36)      NOT NULL,
  tenant_id                 CHAR(36)      NOT NULL,
  order_id                  CHAR(36)      NOT NULL,
  order_item_id             CHAR(36)      NOT NULL,
  closed_qty                DECIMAL(14,3) NOT NULL,
  reason                    VARCHAR(500)  NOT NULL,
  source_delivery_event_id  CHAR(36)      NULL,
  created_by_user_id        CHAR(36)      NOT NULL,
  created_at                DATETIME(3)   NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  idempotency_key           CHAR(36)      NOT NULL,
  request_fingerprint       CHAR(64)      NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_partial_delivery_closures_idempotency (tenant_id, idempotency_key),
  KEY ix_partial_delivery_closures_tenant_order (tenant_id, order_id),
  KEY ix_partial_delivery_closures_order_item (order_item_id),
  KEY ix_partial_delivery_closures_event (source_delivery_event_id),
  CONSTRAINT fk_pdc_tenant      FOREIGN KEY (tenant_id) REFERENCES tenants (id),
  CONSTRAINT fk_pdc_order       FOREIGN KEY (order_id) REFERENCES orders (id),
  CONSTRAINT fk_pdc_order_item  FOREIGN KEY (order_item_id) REFERENCES order_items (id),
  CONSTRAINT fk_pdc_event       FOREIGN KEY (source_delivery_event_id) REFERENCES delivery_events (id),
  CONSTRAINT fk_pdc_created_by  FOREIGN KEY (created_by_user_id) REFERENCES users (id),
  CONSTRAINT chk_pdc_qty_positive CHECK (closed_qty > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

FKs plain RESTRICT throughout (no `ON DELETE` clause) — matches
`delivery_event_items`'/`pod_evidence`'s own precedent exactly: an audit
fact must never vanish via a parent-row cascade. `source_delivery_event_id`
nullable — a closure may reference the attempt that prompted it, or may
be a pure administrative decision with no single triggering attempt.

No column is added to `delivery_event_items`, `order_items`, or `orders`
— fully additive, one new table, consistent with every prior phase's
migration discipline.

## 25. Real QA strategy (design only — not executed)

Exactly your own worked example, traced to expected rows:

- **Order**: 1 item, `ordered = 10`.
- **Trip 1** (existing 7C/7D, unchanged): `delivery_event_items` row 1
  (`ordered_qty=10, delivered_qty=6, rejected_qty=4,
  return_status=PENDING_RETURN`). Order stays `OUT_FOR_DELIVERY`.
  Outstanding/targets credited for 6/10 of commercial value (existing
  mechanism).
- **Admin** reviews the attempt (7E1 read), releases remaining for
  re-plan (7E2 write) once Trip 1's plan is `COMPLETED`: that plan's
  `vehicle_plan_orders` row gets `removed_at` set. A new DRAFT plan is
  created; `addOrderToPlan()` succeeds under the extended eligibility
  rule (`OUT_FOR_DELIVERY` + `remaining=4>0` + no live membership
  elsewhere).
- **Trip 2 dispatch** (7E3): the new plan-level guard's second branch
  admits this order (`dispatched_at IS NOT NULL`, `OUT_FOR_DELIVERY`,
  `remaining>0`) — no `OrderService::transition()` call, no stock check,
  no stock movement, no second invoice.
- **Trip 2 delivery** (existing 7C/7D, unchanged): driver delivers 2,
  rejects 2 → `delivery_event_items` row 2 (`ordered_qty=10` — same
  snapshot as row 1, `delivered_qty=2, rejected_qty=2,
  return_status=PENDING_RETURN`). Cumulative delivered now 8. Order
  **still** `OUT_FOR_DELIVERY` (8<10). Outstanding/targets incrementally
  credited for exactly the new 2 units' value (existing telescoping
  formula, unchanged).
- **Admin closes the remaining 2 permanently** (7E4): one
  `partial_delivery_closures` row (`order_item_id=X, closed_qty=2,
  reason=...`). Cumulative closed = 2. `remaining = 10-8-2 = 0`.

**Expected final state**: `orders.status` = `OUT_FOR_DELIVERY`
(unchanged — section 6). `deliveryProgress` (existing 7B field) =
`PARTIAL` (unaffected by closure, by design — section 7). New resolution
state = `CLOSED_WITH_SHORTFALL`. `delivery_event_items`: exactly 2 rows.
`partial_delivery_closures`: exactly 1 row. `stock_movements`: unchanged
from Trip-1-dispatch time — exactly 1 `SALE` row total, zero new rows
from Trip 2 dispatch or from closure. `invoices`: exactly 1 row, never a
second one. `retailers.outstanding_amount`: incremented exactly twice
total (the 6 and the 2 — both pre-existing 7C mechanism; zero additional
change from closure itself). `credit_notes`: zero rows (7G).
