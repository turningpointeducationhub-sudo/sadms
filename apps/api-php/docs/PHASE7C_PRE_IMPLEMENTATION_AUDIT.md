# Phase 7C — Quantity-Level Partial Delivery: Pre-Implementation Audit & Design

Audit + design only. No code, schema, or production changes were made in
this phase. Phase 7B's schema (`delivery_event_items`, `credit_notes`,
`credit_note_items`) is live in production and empty.

## 1. Current Driver delivery write path (audited, code-grounded)

`DriverPortalController::delivered()` validates the payload and calls
`DriverPortalService::deliverOrder()` (`DriverPortalService.php:683-706`),
which validates the POD-exception payload shape **before** the retry loop
(a client error must never consume a retry), then loops up to 3 times
calling `attemptDeliverOrder()`, retrying only transient deadlocks.

`attemptDeliverOrder()` (`DriverPortalService.php:708-812`), exact order,
all inside one `Database::transaction()`:

1. Lock `vehicle_plans` row (`lockOwnedDispatchedPlan`).
2. Lock `orders` row (`lockActivePlanOrder`).
3. Build fingerprint, check for an existing idempotent event (exact
   replay returns the original outcome with zero new writes; same key +
   different payload throws a 409 via `hash_equals()`).
4. If already `DELIVERED`: return existing outcome, no `transition()` call.
5. If status not in `['DISPATCHED','OUT_FOR_DELIVERY']`: conflict.
6. **`if DISPATCHED: transition(..., 'OUT_FOR_DELIVERY', null)`, then
   unconditionally `transition(..., 'DELIVERED', $notes)`** — both calls
   happen **before** the `delivery_events` INSERT.
7. `Database::insert('delivery_events', [...])`.
8. `Audit::record(...)`.

`Database::transaction()` is depth-counted — `OrderService::transition()`'s
own transaction wrapper nests transparently, no second real transaction.
`OrderService::transition()` re-locks the same already-locked `orders`
row (safe reentrant re-acquisition, not a second lock).

**Critical finding**: today's `DELIVERED` transition is **unconditional**
— the moment a driver submits *any* delivery outcome for a DISPATCHED/
OUT_FOR_DELIVERY order, the order is immediately marked fully DELIVERED,
regardless of what was actually accepted. This call **must become
conditional on delivery outcome** for partial delivery to exist at all —
it is the single largest behavioral change 7C makes to existing code, not
an incidental one.

**Insertion point for `delivery_event_items`**: immediately after the
`delivery_events` INSERT (once `$eventId` is known) and before
`Audit::record(...)` — still inside the same outer transaction, with the
`orders` row (and transitively every `order_items` row for that order)
already locked. No new lock acquisition needed. The cumulative-quantity
validation against prior attempts must run *before* this insert but
*after* the order lock is acquired — i.e., read-then-validate-then-insert,
all inside the existing lock.

## 2. Current OrderService DELIVERED financial triggers (audited)

```php
// OrderService.php:579-608
private static function creditTargets(array $order): void {
    if ($order['sales_executive_id'] === null) return;
    $targets = Database::select('SELECT * FROM targets WHERE sales_executive_id = :e
        AND period_start <= CURDATE() AND period_end >= CURDATE()', [...]);
    foreach ($targets as $target) {
        $contribution = match ($target['metric']) {
            'WEIGHT_KG' => (string) $order['total_weight_kg'],
            'REVENUE' => (string) $order['total_amount'],
            'ORDER_COUNT' => '1',
            default => '0',
        };
        if (Money::isZero($contribution)) continue;
        Database::run('UPDATE targets SET achieved_value = achieved_value + :c WHERE id = :id', [...]);
    }
}

// OrderService.php:610-616
private static function addOutstanding(array $order): void {
    Database::run('UPDATE retailers SET outstanding_amount = outstanding_amount + :amt WHERE id = :id',
        ['amt' => $order['total_amount'], 'id' => $order['retailer_id']]);
}
```

Both read **only order-level aggregates** (`total_weight_kg`,
`total_amount`) — zero per-item awareness today. Both fire
unconditionally inside `transition()`'s `$toStatus === 'DELIVERED'`
branch (line 305-309).

**Double-credit guard, exactly**: neither method has its own idempotency
check. Protection is entirely structural — `OrderStatus`'s transition
table has `DELIVERED => []` (terminal). A second `transition($orderId,
'DELIVERED', ...)` call has `$from = 'DELIVERED'`,
`canTransition('DELIVERED','DELIVERED')` is false, and
`HttpException::businessRule` fires **before** either credit method is
reached. **This guard is exactly what 7C's conditional-DELIVERED change
removes** for intermediate attempts (by design — an order must NOT
reach DELIVERED on a partial attempt), so a new, explicit
double-credit-prevention mechanism is required (designed in section 3).

`raiseInvoice()` (line 534-571) contains **zero quantity logic** — pure
copy of already-computed order totals, guarded by `SELECT id FROM
invoices WHERE order_id = :id` (idempotent, fires only once ever, at
DISPATCHED). Structurally independent of anything this phase changes.

**Worked example inputs** (A: qty 10 @ ₹100, B: qty 5 @ ₹200; attempt
delivers A:6, B:5): today's unconditional trigger would credit the
**full** `$order['total_amount']`/`total_weight_kg` regardless of the
6/10 split. A quantity-aware version needs, per order_item:
`order_items.quantity`, `order_items.line_total` (or `taxable_amount`),
`order_items.weight_kg`, joined against this attempt's
`delivery_event_items.delivered_qty` — i.e. `line_total *
(delivered_qty / quantity)` summed per attempt, in place of
`total_amount`, and the analogous weight-weighted sum in place of
`total_weight_kg`. `ORDER_COUNT`'s flat `'1'` has no natural per-quantity
analog — its timing is addressed in section 3.

## 3. Financial timing model — recommendation

**Option A — credit incrementally per accepted quantity, per attempt.**
Each attempt computes its **own** contribution from its **own**
`delivery_event_items` rows (`SUM(line_total * delivered_qty/quantity)`
for that attempt only) and credits it immediately, inside the same
transaction/idempotency protection already proven for the whole write
path. Double-crediting is prevented **not** by a new lock, but by
construction: a replayed identical request is already short-circuited by
`findIdempotentEvent()` before this code is ever reached (section 1,
step 3) — a *new* attempt only ever computes and credits its own
increment, never a global recompute, so nothing is credited twice by
design.

**Option B — defer all crediting until the order is fully resolved,**
then credit the final net amount once.

**Recommendation: Option A.** SADMS is a wholesale distribution business
where `retailers.outstanding_amount` and `credit_limit` directly drive
real collections/credit decisions. Under Option B, a retailer holding 6
of 10 physically-delivered units for a week (awaiting attempt 2) would
show **zero** outstanding contribution from that order — a material,
avoidable understatement of what they actually owe, and the same lag
applies to Sales Executive achieved-target reporting. Option A keeps both
numbers always reflecting reality: goods physically handed over = money
owed, credited the moment it's true, no lag.

Effects:
- **Outstanding**: incremented per attempt by that attempt's own accepted
  value — never overstated (unlike today's full-order credit), never
  understated for goods already delivered.
- **Targets**: same, proportionally, per attempt.
- **Later credit note**: cleanly separable — since outstanding/targets
  were only ever credited for what was *actually* delivered, the credit
  note's only job is the GST/paper-trail correction between the invoice
  (raised in full at dispatch) and what was ultimately, permanently not
  delivered. It never needs to "reduce" outstanding, because outstanding
  was never inflated in the first place.
- **Partial payment**: fully unaffected — `PaymentService`/
  `orders.total_amount`/`paid_amount`/`payment_status` are untouched by
  this change (decision #8), continuing to compare payments against the
  full invoice amount exactly as today. Outstanding (retailer-level,
  incremental) and order payment status (order-level, invoice-based) are
  and remain two independent numbers serving different purposes.
- **Reporting**: real-time accuracy for live dashboards (today's
  revenue/weight achieved reflects actual deliveries as they happen).
- **Repeated attempts**: sum across all attempts equals exactly the final
  cumulative delivered value, by construction — each attempt credits only
  its own row's contribution, once, ever.

**This is the one piece of financial handling that cannot be deferred out
of 7C** (see section 15) — without it, partial deliveries would have no
later trigger point at all (unlike DELIVERED's removed structural guard),
leaving outstanding/targets silently wrong for the entire gap until full
resolution, which could be days.

## 4. Cumulative quantity correctness

```
remaining(order_item) = order_items.quantity - SUM(delivered_qty across ALL delivery_event_items rows for that order_item_id)
```

**`rejected_qty` does NOT reduce remaining.** Ordered 10, attempt 1
delivers 6/rejects 4 → **remaining = 4**, not 0 — exactly matching
`DeliveryItemProgressService::remainingQtyForItem()`'s existing 7B
formula, unchanged. This is deliberate: it's what lets a later attempt
redeliver the 4 without any special-casing (section 6/11).

A rejected quantity only ever stops being "remaining" one of two ways:
(a) a later attempt's `delivered_qty` consumes it, or (b) an explicit,
**future** (7E, SUPER_ADMIN-only, decision #10) Admin permanent-closure
action. 7C's own minimum scope needs **no schema change** for (b) — see
section 5 for why, and section 15 for what's deferred.

Enforcement: per-row CHECK (`delivered_qty + rejected_qty <=
ordered_qty`, already live in the 7B schema) guards a single attempt's
internal consistency; cross-attempt cumulative correctness (sum of
`delivered_qty` across all attempts ≤ `order_items.quantity`) cannot be
a CHECK constraint (no cross-row SQL CHECK) and **must** be
application-enforced, inside the transaction, after the order lock,
before the insert (section 11).

## 5. `delivery_event_items` semantics — ordered_qty snapshot decision

- `ordered_qty`: **the original `order_items.quantity`**, not "remaining
  at start of this attempt." Recommended and unchanged from the 7B
  design: every attempt row for a given `order_item_id` carries the
  *same* value, a pure historical snapshot for audit immutability. If it
  instead snapshotted "remaining at attempt start," two attempts for the
  same item would show *different* `ordered_qty` values for no reason
  intrinsic to the order itself — worse for audit clarity, and it would
  make the already-established per-row CHECK
  (`delivered+rejected<=ordered_qty`) accidentally *also* enforce the
  cross-attempt cumulative rule for that one row, which is explicitly
  *not* its job (section 4) — conflating a per-row sanity check with a
  cross-row business rule that must live in application code. Keeping
  `ordered_qty` constant across all attempts cleanly separates the two:
  "did this ONE attempt claim more than the whole order line" (CHECK,
  per-row) vs. "did all attempts TOGETHER exceed the order line"
  (application, cross-row).
- `delivered_qty`/`rejected_qty`: this attempt's own outcome for this
  item, nothing more.
- `return_status`: the physical **stock** state of this attempt's
  rejected quantity (NONE/PENDING_RETURN/RETURN_CONFIRMED/WRITTEN_OFF) —
  orthogonal to whether the order_item is still "open" for a future
  delivery attempt. A row can be `PENDING_RETURN` (goods physically in
  transit back) while the item remains fully eligible for redelivery
  once those same goods are confirmed back in stock and redispatched.
  `return_status` never determines "remaining" — only `delivered_qty`
  does (section 4).

Repeat attempts stay fully auditable because nothing is ever overwritten
— each attempt is its own immutable row, and `remaining` is always a
live, re-derivable SUM, never a stored/mutated counter.

## 6. Complete refusal (Ordered 10, Delivered 0, Rejected 10)

- **Delivery event type**: recommend `event_type = 'FAILED'` (existing
  enum value), not `'DELIVERED'` — the rule: `event_type = 'DELIVERED'`
  iff this attempt's `SUM(delivered_qty) > 0` across all items, else
  `'FAILED'`. A `delivery_event_items` row set is still written under
  the `FAILED` parent (delivered_qty=0, rejected_qty=full ordered
  amount, per-item reasons) — `delivery_event_items`' FK to
  `delivery_events` doesn't care about the parent's `event_type`, this is
  pure application-layer determination, no schema change needed.
  `failure_reason` (existing column) carries a top-level code (e.g.
  `CUSTOMER_REFUSED`).
- **Order status**: stays `OUT_FOR_DELIVERY` — same as any partial, just
  at the 0% extreme. No new status (decision #3).
- **Delivery progress**: `PENDING` — unchanged existing
  `DeliveryItemProgressService::deliveryProgress()` logic already
  produces this for `totalDelivered === 0` with item rows present.
- **Remaining quantity**: stays 10 — fully eligible for a future attempt
  or Admin closure, identical to any other rejection (section 4).
- **POD**: the existing 6E3A photo/signature exception mechanism already
  covers this correctly — `photo_exception_flag`/`signature_exception_flag`
  with a reason (e.g. "Customer refused delivery") in place of an
  impossible capture. No change needed.
- **Outstanding/targets**: 0 credited — correctly nothing, under the
  Option A incremental model (section 3).
- **Stock return state**: all 10 units enter `PENDING_RETURN` — same
  two-step model as a partial's rejected portion, just at 100%.
- **Plan completion**: because `event_type = 'FAILED'`,
  `DeliveryProgressClassifier::classify()` — **completely unchanged,
  zero code required** — already buckets this order as `EXCEPTION`
  (`in_array($latestEventType, ['FAILED','SKIPPED'])`), which already
  requires the existing acknowledgment+notes gate before the plan can
  complete (section 7). A genuine partial (`event_type='DELIVERED'`,
  some qty delivered) buckets as `PENDING` instead (order status isn't
  `DELIVERED`, latest event isn't `FAILED`/`SKIPPED`) — also already
  gated. **Both extremes of partial delivery are already correctly
  blocked from silent plan completion by existing, unmodified code.**

## 7. VehiclePlan completion audit — the key finding

`VehiclePlanService::attemptComplete()` (`VehiclePlanService.php:723-859`,
fully traced) does **NOT** require every order to be DELIVERED:

- Locks the plan, then locks every member order `FOR UPDATE` (ID-order),
  re-queries `delivery_events` fresh, classifies each order via
  `DeliveryProgressClassifier::classify()` into
  delivered/cancelled/exceptions/pending.
- `$clean = tally[PENDING]===0 && tally[EXCEPTION]===0`.
- **If not clean, completion still proceeds** — but only with an explicit
  `acknowledged === true` flag and a non-empty `completionNotes`,
  otherwise `HttpException::validation`.
- Writes `completion_snapshot` (JSON: orderId, orderNumber, status,
  latestEventType/Reason/At for every unresolved order) and the same
  into `Audit::record()`.

**This is exactly "Option B" from the brief's own framing** ("allow plan
COMPLETED while recording unresolved partial quantities") — **it already
exists today**, for the FAILED/SKIPPED case. Per section 6's finding,
both a genuine partial (`PENDING` bucket) and a complete refusal
(`EXCEPTION` bucket) already classify into one of the two buckets this
gate already covers.

**Recommendation: zero changes to `VehiclePlanService::complete()`/
`attemptComplete()`/`DeliveryProgressClassifier` for 7C.** The existing
acknowledgment-gated completion-with-snapshot mechanism already satisfies
decision #11 ("plan completion should not silently close unresolved
remaining quantity") without any code change — a plan containing a
partially-delivered order will already refuse to complete without an
explicit Admin acknowledgment and note, and will already record exactly
which orders were left unresolved. This is the single lowest-risk,
highest-confidence finding in this whole audit.

## 8-9. Order lifecycle interaction & re-planning remaining quantity

Order status graph stays exactly as today (decision #3) — a partial
attempt leaves the order at `OUT_FOR_DELIVERY` (previously a momentary
pass-through, now potentially long-lived — a genuine behavior-of-usage
change already flagged in the 7A design, not a schema/graph change).

**Re-planning is currently impossible, and this is NOT a partial-delivery-
specific gap** — it's a pre-existing characteristic that also blocks
re-planning a fully-DELIVERED order (which nobody has ever needed before
now). Two independent, compounding blockers, both confirmed by direct
code trace:

1. `addOrderToPlan()`'s `ORDER_ELIGIBLE_STATUSES = ['APPROVED', 'PACKED']`
   (`VehiclePlanService.php:32`) — `OUT_FOR_DELIVERY` is rejected before
   any membership check even runs.
2. `vehicle_plan_orders.active_order_id` (`UNIQUE(tenant_id,
   active_order_id)`) is **only ever cleared** by `removeOrder()`
   (DRAFT plans only) or `cancel()` (DRAFT/PLANNED plans only) — never by
   `attemptComplete()`. So even if (1) were relaxed, the order's
   membership row from its *original* (now DISPATCHED/COMPLETED) plan is
   still `removed_at IS NULL`, and `addOrderToPlan()`'s `$activeElsewhere`
   check (`VehiclePlanService.php:1294-1420`) would reject a second plan
   with a 409 regardless.

**Minimum change identified, explicitly NOT built in 7C**: (a) extend
plan-completion (or a new, small, separate Admin action) to release
`active_order_id`/set `removed_at` for member orders whose
`DeliveryItemProgressService::deliveryProgress()` is not `FULL` at
completion time, and (b) extend the eligibility check to allow
`OUT_FOR_DELIVERY` orders onto a *new* plan specifically when they have
genuine remaining quantity (never for an order that's merely still
mid-transit with nothing yet attempted). Both changes touch
`VehiclePlanService.php` — a protected file — and are naturally an
Admin-triggered action (fits decision #10's "SUPER_ADMIN only" spirit,
though re-planning-release itself wasn't explicitly named there — flagged
as an open decision). **Deferred to 7E** (Admin reconciliation) — 7C's
quantity-delivery write service functions correctly without this; an
order with remaining quantity simply stays un-replannable until 7E ships,
an honest, acceptable limitation of 7C's minimum scope.

## 10. Idempotency — request shape and fingerprint

```json
{
  "idempotencyKey": "uuid",
  "items": [
    { "orderItemId": "uuid", "deliveredQty": "6.000", "rejectedQty": "4.000", "reason": "Damaged in transit" }
  ],
  "recipientName": "...", "notes": "...",
  "photoExceptionFlag": false, "photoExceptionReason": null,
  "signatureExceptionFlag": false, "signatureExceptionReason": null
}
```

Extends `buildFingerprint()`'s existing `ksort($payload)` +
`hash('sha256', json_encode(...))` (`DriverPortalService.php:1074-1079`)
minimally: **before** ksort/encode, (1) sort the `items` array by
`orderItemId` ascending (client array order must never affect the hash),
(2) `ksort()` each item's own keys individually, (3) `ksort()` the
top-level payload as today. Same key + same canonicalized payload →
replay the original committed outcome (section 1's existing mechanism,
unchanged). Same key + a canonicalized payload that differs in any
field (including quantities) → 409, via the existing
`assertFingerprintMatches()`/`hash_equals()` path, unchanged.

## 11. Lock order / concurrency

Reuses every existing primitive, no new lock type:

1. `Database::transaction()` (existing).
2. Lock `vehicle_plans` row (existing, first — `lockOwnedDispatchedPlan`).
3. Lock `orders` row (existing, second — `lockActivePlanOrder`).
4. **[NEW]** Re-read cumulative `delivered_qty` per `order_item_id` for
   this order, fresh, inside the lock (no separate lock needed —
   `delivery_event_items` rows are only ever written by this same code
   path, which always acquires the order lock first, so the order lock
   transitively serializes them).
5. **[NEW]** Validate requested quantities against freshly-read remaining;
   reject with a business-rule error if any item would exceed it.
6. Insert `delivery_events` (existing).
7. **[NEW]** Insert `delivery_event_items` rows (insertion point, section 1).
8. **[NEW]** Conditionally call `transition(..., 'DELIVERED', ...)` —
   only if this attempt's cumulative delivered now equals total ordered
   across every item (or a future Admin closure resolves it) — replacing
   today's unconditional call.
9. **[NEW]** Compute and credit this attempt's own incremental
   outstanding/target contribution (section 3).
10. Commit.

**Concurrency risks, addressed**:
- **Two simultaneous Driver submissions, same order**: serialized by the
  existing order-row `FOR UPDATE` lock (step 3) — the second request
  blocks, then re-reads cumulative quantities *after* acquiring the lock
  (step 4), correctly seeing the first attempt's consumption before
  validating its own.
- **Admin cancellation racing partial delivery**: `OrderService::transition()`
  locks the *same* `orders` row first (confirmed, `OrderService.php:255`)
  — naturally serialized against this same lock; whichever transaction
  commits first wins, the other observes the updated status and either
  proceeds or fails its own precondition check cleanly.
- **Plan completion racing delivery**: `attemptComplete()` locks
  `vehicle_plans` then member `orders` (confirmed,
  `VehiclePlanService.php:729-735`) — **the same plan-before-order lock
  order** `attemptDeliverOrder()` already uses. Consistent lock ordering
  across both paths means a genuine race serializes cleanly with no
  lock-order-inversion deadlock risk.
- **Second attempt racing first attempt**: identical to the first bullet
  — order-row lock plus idempotency-key uniqueness (a genuinely new
  attempt gets its own key and is naturally serialized).

Reuse the existing `isTransientDeadlock()` retry policy (already in
`DriverPortalService::deliverOrder()`'s outer loop) unchanged — nothing
about this design introduces a new deadlock class beyond what that policy
already handles.

## 12. Stock semantics — proof of no double movement

Dispatch already deducted the **full** `order_items.quantity` from
`products.stock_qty` via the existing, unmodified `deductStock()` (fires
once, only at DISPATCHED). **7C's delivery-write path calls zero
stock-writing code** — this is the entire proof: accepted quantity needs
no further stock movement (already deducted, now confirmed delivered);
rejected quantity enters `PENDING_RETURN` (a `delivery_event_items`
column value, not a `products.stock_qty` write) because it's physically
still outside the warehouse. Exactly **one** deduction (dispatch) and at
most **one** restoration (a future, separate, 7F-only Admin/Godown
confirmation) can ever occur per unit — guaranteed by 7C simply never
touching `Stock`/`deductStock`/`restoreStock` at all, which is also why
`Stock` needs zero changes in 7C (confirmed in the protected-files list,
section marked below).

## 13. Credit-note timing — recommendation

**Recommend: only when Admin explicitly, permanently closes remaining
quantity** (the future 7E closure action) — not on driver rejection, not
merely on physical return confirmation.
- Not on rejection: the quantity might still be redelivered (section 4);
  creating and potentially reversing a credit note for a temporary state
  is poor GST practice — credit notes should represent settled facts.
- Not on return confirmation alone: that's a pure stock event
  (section 5's `return_status`), independent of whether Admin has decided
  to give up on redelivery — goods can be safely back in the warehouse
  and still awaiting a redispatch decision.
- **On permanent closure**: this is the one moment it's certain the
  invoiced-but-undelivered quantity will never be delivered — exactly the
  fact a credit note exists to document. Best for GST correctness (final,
  not tentative), Tally mapping (one real Credit Note voucher per settled
  decision), and it never touches `retailers.outstanding_amount` at all
  under the Option A-incremental model (section 3) — outstanding was
  never inflated by the undelivered portion in the first place, so
  nothing needs "reducing." Payment already received and any future
  redelivery are both cleanly unaffected by this timing choice.

Not implemented in 7C — explicitly deferred to 7G, per decision that
credit note generation is out of scope until then.

## 14. Customer credit interaction

Re-confirms the Phase 7B finding, orthogonal to the financial-timing
choice in section 3: `retailers.outstanding_amount` (flat column) and
`orders.total_amount`/`paid_amount`/`payment_status` (order-level,
amount-only, decision #8, untouched by this phase) are two separate
mechanisms. A retailer can still pay more against a *specific order's*
invoice than that order's eventual credit-note-adjusted net liability
(e.g. ₹8,000 paid against a ₹10,000 invoice later credit-noted to ₹6,000
net) — this is a per-order overpayment question, unaffected by whether
outstanding is credited incrementally (Option A) or all-at-once
(Option B). The existing flat schema cannot safely represent "this
specific excess becomes a future-applicable credit/advance" (per decision
#9: no auto-refund, no negative outstanding). **Confirmed**: a future
append-only ledger table (e.g. `retailer_credit_ledger`: id, tenant_id,
retailer_id, source_type, source_id, amount, balance_after, created_at,
created_by_user_id — mirroring `stock_movements`' own append-only
pattern) is the right design, **not implemented in 7C** — 7C's own scope
never triggers this path (no credit notes are generated in 7C at all).

## 15. Proposed 7C implementation boundary

**In scope for 7C**:
- Quantity delivery write service: extends `DriverPortalService::
  attemptDeliverOrder()` at the identified insertion point (section 1) —
  accept/validate per-item quantities, write `delivery_event_items`.
- Cumulative validation (section 4/11) — application-level, inside the
  existing lock.
- Idempotency (section 10) — extends the existing fingerprint mechanism.
- Conditional DELIVERED transition — replaces today's unconditional call
  with "only when cumulative delivered resolves the whole order."
- Minimally necessary financial handling (section 3) — **cannot be
  separated out**: without at least the incremental outstanding/target
  credit, a partial delivery would have zero trigger point for ever
  crediting anything (today's structural DELIVERED-is-terminal guard is
  removed for intermediate attempts by this same phase's own core
  change), silently understating retailer outstanding and SE achievement
  for however long remaining quantity stays unresolved. This is the one
  place 7C must touch `OrderService.php` (a new method alongside, not
  replacing, the existing `creditTargets()`/`addOutstanding()` — those
  stay exactly as-is for the still-common full-delivery-in-one-attempt
  case, which continues to reach DELIVERED exactly as today and use the
  exact same unmodified full-credit path).
- Quantity-aware delivery progress — already fully built in 7B
  (`DeliveryItemProgressService`), needs no new code, only becomes "live"
  once real rows exist.

**Deferred to 7D** (Driver UI): per-item quantity entry screen,
client-side validation, updated POD consent copy.

**Deferred to 7E** (Admin reconciliation): Orders list/detail derived
columns, delivery-attempts view, per-attempt POD viewer, the Admin
remaining-quantity permanent-closure action (and its `delivery_events
.event_type` extension, e.g. `ADMIN_CLOSURE` — a small additive ENUM
change, not needed until this phase), and the re-planning
membership-release mechanism (section 9).

**Deferred to 7F** (stock return workflow): Admin/Godown physical-return
confirmation UI and the actual `products.stock_qty` restoration trigger.

**Deferred to 7G** (accounting/Tally): credit note generation
(section 13), Tally export mapping.

## 16. Real QA strategy (design only — not executed)

- **Order state needed**: one real order, DISPATCHED (invoice already
  raised, stock already deducted), assigned to a DISPATCHED vehicle plan,
  with ≥2 order_items so a genuinely mixed partial/full split is provable
  (mirrors this document's own worked example: e.g. Product A qty 10,
  Product B qty 5).
- **Quantities to deliver/reject**: A delivered 6/rejected 4 (reason:
  "Shop declined — budget"), B delivered 5/rejected 0 — one item fully
  resolved, one item genuinely partial, in the same attempt.
- **Expected `delivery_event_items`**: exactly 2 rows, both pointing at
  the one new `delivery_events` row (`event_type='DELIVERED'`, since
  total delivered > 0): A (ordered_qty=10, delivered=6, rejected=4,
  return_status=PENDING_RETURN, reason populated), B (ordered_qty=5,
  delivered=5, rejected=0, return_status=NONE).
- **Expected order status**: stays `OUT_FOR_DELIVERY` — cumulative
  delivered (A:6+B:5=11) < total ordered (A:10+B:5=15), so the new
  conditional DELIVERED transition does **not** fire.
- **Expected delivery progress**: `PARTIAL` (11 of 15 delivered).
- **Expected target/outstanding effects**: incremental credit for
  exactly A's 6/10 line value + weight and B's full 5/5 line value +
  weight — provably less than the order's full `total_amount`/
  `total_weight_kg` (the pre-7C behavior this QA is specifically proving
  is no longer what happens).
- **Expected stock movement**: **zero** new `stock_movements` rows and
  **zero** change to `products.stock_qty` — proving section 12's claim
  directly against real data (stock was already deducted at dispatch;
  this attempt touches no stock code at all).
- **Rollback/recovery considerations**: this QA writes real
  `delivery_event_items` rows against a real order — before running it,
  capture the order's pre-QA state (status, `orders.total_amount`,
  `retailers.outstanding_amount`, the relevant `targets.achieved_value`
  rows, `products.stock_qty` for both SKUs) so every effect can be
  independently verified against a known baseline, exactly the same
  before/after-row-count discipline already used for every migration
  gate in this engagement. Because this QA is a **real, partial**
  delivery (not a full one), the order will be left genuinely
  OUT_FOR_DELIVERY with real remaining quantity afterward — recovery, if
  needed, means either completing a second real attempt to resolve it or
  (once available) an explicit Admin closure; it should **not** be
  "undone" by manually rewriting `orders.status` or deleting the
  `delivery_event_items` rows, which would falsify the audit trail this
  whole feature exists to create.

## Protected files this design would actually touch (future 7C implementation)

- **`DriverPortalService.php`** — extend `attemptDeliverOrder()` at the
  identified insertion point (section 1); make the DELIVERED transition
  conditional; extend the fingerprint canonicalization (section 10).
- **`OrderService.php`** — add one new method (alongside, not replacing,
  `creditTargets()`/`addOutstanding()`) for incremental per-attempt
  credit (section 3), called from the new `DriverPortalService` code path.

**Confirmed NOT needing any change for 7C's minimum scope**:
`OrderStatus.php` (transition graph untouched, decision #3),
`OrderController.php`, `VehiclePlanService.php` (both dispatch and
completion — section 7's key finding), `PaymentService.php` (decision
#8), any stock-writing code (section 12), `PodEvidenceService.php`
(unchanged since the 7A design, section 9 of that document).
