# Phase 7A — Partial Delivery / Quantity-Level Acceptance: Audit & Design

Audit + design only. No code, schema, or production changes were made in
this phase.

## 1. Current order lifecycle (audited, code-grounded)

`src/Domain/OrderStatus.php:16-27` — the complete, authoritative transition map:

```
PENDING          -> APPROVED, REJECTED, CANCELLED
APPROVED         -> PACKED, CANCELLED
PACKED           -> DISPATCHED, CANCELLED
DISPATCHED       -> OUT_FOR_DELIVERY, CANCELLED
OUT_FOR_DELIVERY -> DELIVERED, CANCELLED
DELIVERED        -> [] (terminal)
CANCELLED        -> [] (terminal)
REJECTED         -> [] (terminal)
```

Enforced solely by `OrderStatus::canTransition()` (line 42-45), called from
`OrderService::transition()` (`OrderService.php:263`), which row-locks the
order first (`Database::lockRow`, line 255). `PERMITTED_BY_ROLE` (line
36-40) separately restricts which roles may drive which transitions.

**Confirmed absent, everywhere** (grepped across `apps/api-php` and
`apps/web/src`): `PARTIALLY_DELIVERED`, `RETURNED`, `PARTIALLY_RETURNED`,
`RESCHEDULED` — zero matches, in code or schema.

**Live transition callers:**
- To `DELIVERED`: exactly one path — `DriverPortalService.php:768`, inside
  the driver delivery-attempt flow. It first calls `transition(...,
  'OUT_FOR_DELIVERY', ...)` at line 766, then unconditionally `transition(...,
  'DELIVERED', ...)` at line 768 — today, `OUT_FOR_DELIVERY` is a momentary
  pass-through inside the same request, not a status orders sit in for any
  real duration.
- To `DISPATCHED`: exactly one path — `VehiclePlanService.php:620`, during
  vehicle-plan dispatch.

**Bonus finding, directly relevant to section 6 below**: the existing
`CANCELLED`/`REJECTED` handling (`OrderService.php:320-341`) already
restores stock only `if (in_array($from, ['DISPATCHED',
'OUT_FOR_DELIVERY'], true))` — i.e. "only return stock if it actually
left the warehouse." This is the exact pattern partial-delivery stock
return should extend, not replace.

## 2. Current quantity model (audited, code-grounded)

| Table | ordered | dispatched | delivered | cancelled | returned | accepted |
|---|---|---|---|---|---|---|
| `orders` | yes (`total_quantity`, aggregate only) | no | no | no | no | no |
| `order_items` | yes (`quantity`, single column) | no | no | no | no | no |
| `stock_movements` | no | yes, implicitly (`SALE` movement `quantity`) | no | no | enum value `RETURN` exists, unused today | no |
| `invoices` | no (money totals only, copied from `orders`) | no | no | no | no | no |
| `invoice_items` | **table does not exist** | — | — | — | — | — |
| `retailers.outstanding_amount` | no (flat money column, not a ledger) | — | — | — | — | — |
| `targets.achieved_value` | no (lump metric value per triggering event) | — | — | — | — | — |
| payment allocations | **no such table/concept exists** — `payments` is flat, tied to `order_id`/`retailer_id`, no per-invoice/per-item split | — | — | — | — | — |
| `delivery_events` | no quantity column at all (order-level, one row per attempt) | — | — | — | — | — |
| `pod_evidence` | no quantity column (event/order-scoped only) | — | — | — | — | — |

**Cross-cutting gap**: no table, at any granularity, currently stores an
*accepted* quantity distinct from the original order quantity.
`delivery_events.event_type = 'DELIVERED'` is a binary whole-order flag.
`order_items.quantity` is immutably the original order. There is no
live/current-state quantity anywhere in the schema today.

`delivery_events`' full current column list (post-6E3A):
`id, tenant_id, vehicle_plan_id, vehicle_plan_stop_id, order_id, event_type
('ARRIVED'|'DELIVERED'|'FAILED'|'SKIPPED'), stop_arrival_flag,
recorded_by_driver_id, recorded_by_user_id, idempotency_key,
request_fingerprint, recipient_name, recipient_phone, notes,
photo_exception_flag, photo_exception_reason, signature_exception_flag,
signature_exception_reason, failure_reason, latitude, longitude,
created_at`. No unique constraint on `order_id` — multiple delivery
attempts per order are already schema-legal today.

`pod_evidence`'s full current column list: `id, tenant_id,
delivery_event_id, order_id, evidence_type, status, upload_token,
request_fingerprint, storage_key, mime_type, byte_size, sha256,
active_signature_event_id, uploaded_by_user_id, created_at, attached_at,
deleted_at`. Order/event-scoped only.

## 3. Current financial side effects (audited, code-grounded)

Both financial-trigger blocks live inside `OrderService::transition()`
itself — **there is no separate `InvoiceService` or `StockService`**;
`raiseInvoice()`/`deductStock()`/`restoreStock()` are private methods on
`OrderService`.

**A. PACKED -> DISPATCHED** (`OrderService.php:299-303`):
```php
if ($toStatus === 'DISPATCHED') {
    $updates['dispatched_at'] = $now;
    self::deductStock($order);
    self::raiseInvoice($order);
}
```
- `deductStock()` (line 465-503): atomic conditional `UPDATE products SET
  stock_qty = stock_qty - :qty WHERE stock_qty >= :qty` per `order_items`
  line, using the full ordered quantity. Writes one `stock_movements` row
  per line (`type='SALE'`).
- `raiseInvoice()` (line 534-571): creates exactly one `invoices` row,
  guarded by `SELECT id FROM invoices WHERE order_id = :id` — one invoice
  per order, minted from the order's own already-computed aggregate
  totals (`aggregateTotals()`, line 414-454, which sums `order_items` at
  order-`create()`/recalculation time). No independent recomputation from
  a "dispatched quantity" — dispatch just copies existing order totals
  onto a new invoice row.

**B. OUT_FOR_DELIVERY -> DELIVERED** (`OrderService.php:305-309`, reached
via `DriverPortalService::attemptDeliverOrder()`, line 708-812):
```php
if ($toStatus === 'DELIVERED') {
    $updates['delivered_at'] = $now;
    self::creditTargets($order);
    self::addOutstanding($order);
}
```
- `addOutstanding()` (line 610-616): `UPDATE retailers SET
  outstanding_amount = outstanding_amount + :amt` where `:amt =
  $order['total_amount']` — the **full order total**, unconditionally.
- `creditTargets()` (line 579-608): credits `total_weight_kg`,
  `total_amount`, or a flat `1`, per matching active `targets` row — all
  from **order-level aggregate totals**, unconditionally.
- No stock effect (already deducted at dispatch), no invoice
  effect (already raised at dispatch).
- `PaymentService::statusFor()` (`PaymentService.php:291-306`) is purely
  amount-based (`UNPAID`/`PAID`/`PARTIAL` from received vs. stored
  `total_amount`) — **already fully decoupled from goods acceptance**.
  This is the one piece of the current model that needs no change at all
  for partial delivery.

**Calculations that structurally assume full delivery** (would be wrong,
unmodified, once partial acceptance exists):
- `OrderService.php:611-615` (`addOutstanding`) — credits full order
  value regardless of what was actually accepted.
- `OrderService.php:591-597` (`creditTargets`, WEIGHT_KG/REVENUE) — credits
  full order weight/revenue regardless of acceptance.
- `OrderService.php:465-503` (`deductStock`) — not "wrong" under today's
  all-or-nothing model, but is the point that needs a return path once
  partial acceptance exists.
- `OrderService.php:553-570` (`raiseInvoice`) — minted from full order
  totals before any delivery outcome exists; consistent today only
  because delivery is currently all-or-nothing.

## 4. Business scenarios

- **A. Full delivery** (10/10): unchanged — today's behavior exactly.
- **B. Partial delivery** (6 accepted / 4 rejected): needs a per-item
  delivery-outcome record (section 7); order-level status question is
  section 10.
- **C. Complete refusal** (0/10): distinguishable from "never attempted"
  via `delivery_events.event_type = 'FAILED'` (already exists in the
  enum) with a `delivery_event_items` row per line showing
  `delivered_qty=0`.
- **D. Partial + later re-delivery**: multiple `delivery_events` rows per
  order (already schema-legal today — no unique constraint on
  `order_id`); cumulative delivered quantity tracked across attempts
  (section 11).
- **E. Partial + permanent rejection of remainder**: an explicit Admin
  closure action (section 12), not an automatic timeout.
- **F. Partial + payment**: already safe today — `PaymentService` is
  amount-only and has zero awareness of order status or quantity. The
  ₹10,000 invoice / ₹3,000-paid / partly-accepted-goods case requires no
  change to the payments module itself; the invoice's *total* is what
  may change (via a credit note, see section 5), not how payment against
  it is tracked.

## 5. Accounting model decision

**OPTION A — Invoice full order at dispatch (unchanged), credit note for
rejected quantity.**
- *Correctness*: matches current architecture exactly — zero change to
  invoice timing or `raiseInvoice()`.
- *GST*: this is the standard, auditor-familiar pattern (credit notes for
  post-invoice quantity discrepancies are explicitly provided for in GST
  practice) and — critically — keeps invoice issuance at dispatch time,
  which is when e-way bills/GST compliance expect a tax invoice to
  accompany goods in transit.
- *Complexity*: low-medium. Existing invoice numbering/`raiseInvoice()`
  untouched; adds a new `credit_notes` (+ items) table and a settlement
  step.
- *Invoice numbering compatibility*: high — the original invoice sequence
  is never touched; a credit note gets its own separate numbering series
  (standard practice).
- *Tally*: high — Tally has a native "Credit Note" voucher type referencing
  an original Sales voucher. This is the cleanest possible mapping.
- *Stock*: dispatch still deducts full quantity immediately (unchanged);
  the credit note settlement is what triggers the (two-step, confirmed)
  stock return — matches section 6.
- *Cancellation*: doesn't conflict with the existing whole-order
  `CANCELLED` path. Bonus: today `DISPATCHED -> CANCELLED` is legal even
  though an invoice already exists at that point (per section 1's audit)
  — how that invoice is currently handled on full post-dispatch
  cancellation was outside this audit's evidence and should be checked in
  7B, but the credit-note mechanism this option introduces is a natural
  fit for that existing gap too, as a byproduct, not a requirement of
  this phase.
- *Audit trail*: excellent — original invoice stays immutable; credit
  note is a separate, explicit, referenced document.

**OPTION B — Defer invoice finalization until delivered quantity is
known.**
- *GST*: significant compliance risk — GST/e-way-bill practice expects an
  invoice to accompany goods at time of dispatch/removal, not after
  delivery is confirmed (which, under scenario D, could be days later).
- *Complexity*: high — moves `raiseInvoice()`'s trigger point, complicates
  numbering guarantees, and has no clean answer for "when is delivery
  outcome final" under repeat-attempt scenario D.
- *Tally*: medium — no clean native concept for "goods dispatched,
  invoice pending."
- Not recommended.

**OPTION C — Invoice delivered quantity only (never invoice rejected
quantity).**
- Same dispatch-time GST/e-way-bill problem as B, but worse: goods leave
  the warehouse with no invoice reference at all for the eventually-
  rejected portion — a harder-to-explain gap in a GST audit than B's
  merely-delayed invoice.
- *Tally*: low — fights against the standard Sales-Voucher +
  Credit-Note pairing that Option A uses natively.
- Not recommended.

**Recommendation: Option A.** Lowest structural change to the existing
single-invoice-per-order model, keeps invoice timing GST/e-way-bill
compliant, and gives the cleanest audit trail and Tally mapping.

## 6. Stock design

Do **not** auto-restore rejected quantity to `products.stock_qty`
immediately on the driver's delivery-attempt submission — physical
custody of the rejected goods is still with the driver/vehicle at that
moment, not counted back into the warehouse. Auto-restoring at that
instant would let the system oversell before a physical recount.

**Recommended two-step model**, reusing the existing (currently unused)
`stock_movements.type = 'RETURN'` enum value:

1. At delivery-attempt time: write a `stock_movements` row
   (`type='RETURN'`) associated with the new `delivery_event_items` row,
   in a `PENDING_RETURN` state. This does **not** touch
   `products.stock_qty` yet.
2. A separate, explicit Admin/Godown confirmation action (new, simple —
   7F) is the only thing that increments `products.stock_qty` and marks
   the movement `RETURN_CONFIRMED`.

Also needs a `WRITTEN_OFF` outcome (goods damaged/lost before physically
returning) so Admin isn't forced into a fictitious stock restoration for
goods that never actually came back.

## 7. Proposed data model (minimum additive)

**New table: `delivery_event_items`**
```
id                uuid, pk
tenant_id
delivery_event_id  FK -> delivery_events.id
order_item_id      FK -> order_items.id
ordered_qty        decimal(14,3)   -- snapshot at attempt time; order_items.quantity itself is never modified
delivered_qty      decimal(14,3)
rejected_qty       decimal(14,3)
reason             text, nullable
return_status      enum('NOT_APPLICABLE','PENDING_RETURN','RETURN_CONFIRMED','WRITTEN_OFF') default 'NOT_APPLICABLE'
created_at
UNIQUE (delivery_event_id, order_item_id)
CHECK (delivered_qty >= 0 AND rejected_qty >= 0 AND delivered_qty + rejected_qty <= ordered_qty)
```
Mirrors the CHECK-constraint, additive-migration convention already
established in `2026_09_10_delivery_events_pod_exceptions.sql`.

**New tables (if Option A is approved for 7B+): `credit_notes` /
`credit_note_items`** — `credit_notes(id, tenant_id, order_id,
invoice_id, credit_note_number, reason, subtotal/tax columns mirroring
invoices, total_amount, created_at, created_by)`; `credit_note_items(
credit_note_id, order_item_id, quantity, amount)`.

**No changes to `orders`, `order_items`, `delivery_events`, or
`pod_evidence`** — `order_items.quantity` stays the immutable original
order, exactly as required. No redundant rollup/status column is added to
`orders`; delivery progress is derived on read (see section 10), mirroring
the already-shipped `PodEvidenceService::derivePodStatus()` pattern rather
than duplicating state.

## 8. Delivery-event relationship

**Recommended: one `delivery_events` row + multiple `delivery_event_items`
children** — exactly the direction proposed in the brief. This:
- keeps every existing `delivery_events` column and all existing
  DriverPortalService logic around it completely unmodified;
- extends purely via a new child table;
- inherits idempotency protection for free — `delivery_events`' existing
  `idempotency_key`/`request_fingerprint` already guard the whole
  attempt; `delivery_event_items` rows are inserted in the same
  transaction as their parent, so a retried/duplicate request is blocked
  at the parent row exactly as today.

## 9. POD behavior

No change to `pod_evidence` schema or to `PodEvidenceService` (its
`stage()`/`finalize()`/`attach()`/`reserve()`/`writeToStorage()` are
explicitly protected and untouched). POD already attaches to
`delivery_event_id`, and since each delivery attempt is its own
`delivery_events` row, each attempt's photo/signature already correctly
scopes to "what was captured for that specific attempt."

What changes (7D, UI/copy only): the driver-facing screen should render
the attempt's `delivery_event_items` list above the signature pad, and
update consent copy so the signature explicitly confirms "goods and
quantities recorded as delivered **in this attempt**" — not a blanket
whole-order claim.

## 10. Order status model

**Option 1 — Add `PARTIALLY_DELIVERED` status.** Immediately visible in
every status-based query without joining `delivery_event_items`, but
requires editing `OrderStatus.php`'s `canTransition()`/
`PERMITTED_BY_ROLE` (protected lifecycle logic), and requires deciding
whether it's terminal or can transition onward to `DELIVERED` (remainder
later delivered) or `CANCELLED` (remainder permanently rejected) — real
new transition-graph complexity.

**Option 2 — Keep existing statuses; expose a derived `deliveryProgress`
field.** Order status stays exactly as today (still reaches `DELIVERED`
once fully resolved, whether in one attempt or after several); a new
computed field (`FULL`/`PARTIAL`/`PENDING`/`NONE`), derived from
`delivery_event_items` on read, is surfaced on Orders list/Order Detail —
directly reusing the already-shipped `podStatus` pattern from 6E3B. Zero
changes to `OrderStatus.php`. Trade-off: an order with an unresolved
partial delivery now genuinely sits at `OUT_FOR_DELIVERY` for a real
duration (today that status is a momentary pass-through, per section 1)
— a behavior-of-usage change, not a schema change, and one that needs the
derived field precisely to stay discoverable.

**Recommendation: Option 2.** Lowest risk to protected transition logic,
reuses a proven pattern from this same codebase. Revisit
`PARTIALLY_DELIVERED` as a real status only if operational experience
shows the derived-field approach insufficient.

**Critical caveat, not to be glossed over**: under Option 2, order status
still reaches `DELIVERED` eventually (on full resolution or explicit
Admin closure), which means `OrderService::transition()`'s
`$toStatus === 'DELIVERED'` branch (`addOutstanding`/`creditTargets`,
today unconditional on full order totals) **must become quantity-aware**
— crediting only the net-accepted amount, with the credit note (section
5) carrying the rejected portion. This is the single highest-risk code
change in the whole design (see section 17, phase 7C) — it touches
already-protected financial trigger logic directly.

## 11. Repeat delivery

- **Storage**: each attempt = one new `delivery_events` row with its own
  `delivery_event_items` children (already schema-legal today — no
  unique constraint on `delivery_events.order_id`).
- **Remaining quantity**: `order_items.quantity - SUM(delivery_event_items
  .delivered_qty WHERE order_item_id = X)` across all attempts, computed
  on read — not stored redundantly.
- **Duplicate delivery prevention**: reuses the existing
  `idempotency_key`/`request_fingerprint` mechanism already enforced by
  `DriverPortalService` — unchanged.
- **Cumulative cannot exceed ordered**: enforced two ways — (a) the
  per-row CHECK constraint (`delivered_qty + rejected_qty <= ordered_qty`)
  guards a single attempt's internal consistency; (b) an
  application-level cumulative check, executed inside the same row-locked
  transaction described in section 15, guards cross-attempt correctness
  (a CHECK constraint alone cannot enforce a cross-row `SUM`).
- **POD per attempt**: unchanged — each new `delivery_events` row gets its
  own independent `pod_evidence` rows, exactly as today.

## 12. Cancellation/rejection

- **Remaining quantity cancelled by Admin** (scenario E): a new Admin
  action (7E) writes a closing `delivery_event_items`-bearing record for
  the unresolved remainder (`rejected_qty = remaining`,
  `return_status` set per Admin's choice), letting the derived
  `deliveryProgress` resolve and allowing `OrderService` to finally reach
  `DELIVERED` with the quantity-aware financial trigger (section 10)
  crediting only the net-accepted amount.
- **Rejected quantity returned to stock**: entirely governed by the
  two-step confirmation flow (section 6) — independent of whether the
  order itself has been administratively closed.
- **Partially paid order**: no structural change needed —
  `PaymentService` is already amount-based and decoupled from
  status/quantity.
- **Payment reversal constraints**: if a credit note reduces an invoice
  below what's already been paid (e.g. retailer paid ₹10,000 in full,
  only ₹6,000 of goods ultimately accepted), SADMS needs an explicit
  policy — refund cash, credit toward the retailer's next order, or carry
  a negative outstanding balance. **Flagged as an open business decision,
  not resolved in this phase.**
- **Completed vehicle plan containing partial delivery**: `VehiclePlanService`'s
  plan-completion logic was not part of this round's audit scope and its
  exact completion-trigger condition (order-status-based, most likely)
  needs a dedicated follow-up audit before 7C — if it keys off order
  status alone, it will need to learn to recognize "this stop's delivery
  attempt is done" independent of whether the underlying order has
  reached `DELIVERED` yet. **Flagged as a required pre-7C follow-up
  audit.**
- Every item above is strictly additive; `OrderStatus.php`'s
  `canTransition()`/`PERMITTED_BY_ROLE` and the existing
  `CANCELLED`/`REJECTED` stock-restoration logic (section 1's bonus
  finding) are untouched and continue to govern whole-order cancellation
  exactly as today.

## 13. Tally compatibility

- **Sales voucher / Invoice**: unchanged under Option A — maps 1:1 to the
  existing `invoices` row, raised in full at dispatch, same numbering.
- **Credit note**: maps to Tally's native Credit Note voucher type,
  referencing the original sales voucher — a first-class, well-supported
  concept for exactly this scenario.
- **Stock journal/movement**: the two-step return-confirmation model
  (section 6) maps to Tally's "Rejection In"/Stock Journal voucher types,
  naturally triggered at the same moment as the credit note (both fire
  post physical-confirmation).
- **Outstanding receivable**: Tally derives outstanding from posted
  Sales/Receipt/Credit-Note vouchers automatically; since
  `retailers.outstanding_amount` is a flat running total (not a ledger)
  in SADMS today, a future Tally export needs to post the three voucher
  types separately rather than exporting one net number — a note for the
  later Tally-integration phase, not resolved here.

## 14. UI design

**Driver Portal (7D)**: per order item — Product, Ordered, editable
"Delivering now", derived "Not accepted", Reason (required if not-accepted
> 0). Client-side guards mirror the server contract (no negative
quantities, `delivering_now + not_accepted <= remaining_qty`) but are UX
only — the real boundary is server-side validation inside the row-locked
transaction (section 15), never trusting a client-sent remaining value.
Reuses the existing photo/signature capture UI unchanged, with the
item-quantity table and updated consent copy (section 9) added above it.

**Admin (7E)**: Orders list/Order Detail gain derived columns — Ordered,
Delivered (cumulative), Pending/Remaining, Rejected (cumulative), Return
status per line, Delivery attempts (count + expandable list), POD per
attempt (extends the existing `PodEvidenceViewer` to accept a specific
`delivery_event_id` rather than always "the order's evidence," since an
order can now have more than one attempt/POD set).

## 15. Concurrency/idempotency

**Recommended lock order** (reuses existing primitives, no new locking
infrastructure):

1. `Database::transaction()` wraps the whole submission — same pattern
   `DriverPortalService::attemptDeliverOrder()` already uses.
2. Row-lock the `orders` row first (`Database::lockRow('orders',
   $orderId)`) — the exact same lock `OrderService::transition()` already
   takes today (`OrderService.php:255`); no new lock ordering relative to
   existing code.
3. Inside that lock, re-read current cumulative delivered/rejected
   quantities per `order_item_id` fresh (not a pre-transaction cached
   value) before validating the new attempt against `remaining_qty`.
4. Insert the new `delivery_events` row (existing
   idempotency_key/request_fingerprint uniqueness still guards
   exact-duplicate replay) and its `delivery_event_items` children, still
   inside the same lock.
5. Only after that insert succeeds, call `OrderService::transition()` (if
   this attempt fully resolves the order) — reusing the *same*
   already-held orders-row lock, not a second acquisition.
6. Commit.

This closes the TOCTOU gap where two concurrent attempts could each read
"4 remaining" and both try to deliver 4 (double-delivering 8 against a
pool of 4) — since the order-row lock is held continuously from the
cumulative-quantity read through the write.

## 16. Migration strategy

Purely additive: new `delivery_event_items` table (+ `credit_notes`/
`credit_note_items` if Option A is approved for 7B+). No `ALTER` to any
existing table's columns for the core feature. Reuses the exact
`information_schema`-guarded, run-twice-safe idempotent pattern already
established in `2026_09_10_delivery_events_pod_exceptions.sql` and
`2026_09_08_vehicle_plan_completion.sql`. No forced backfill: existing
historical `DELIVERED` orders simply have zero `delivery_event_items`
rows, which correctly reads as "no partial-delivery detail recorded for
this pre-feature order" — under Option 2's derived-field model, an order
already `DELIVERED` with no such rows defaults `deliveryProgress` to
`FULL` by definition (pre-feature deliveries were always all-or-nothing).

## 17. Rollout plan

1. **7B — Data foundation**: additive/idempotent migration only
   (`delivery_event_items`, + `credit_notes`/`credit_note_items` if
   Option A locked in). No service/controller/UI changes — nothing reads
   or writes the new tables yet. Deploy, verify schema, zero behavior
   change.
2. **7C — Quantity delivery service** (highest risk): extend
   `DriverPortalService::attemptDeliverOrder()` to accept/validate
   per-item quantities, write `delivery_event_items`, implement the
   row-locked cumulative check (section 15), and make
   `OrderService::transition()`'s `DELIVERED` financial triggers
   quantity-aware. Also resolve the `VehiclePlanService` completion-logic
   follow-up flagged in section 12. Recommend a dedicated audit-before-
   implement pass and a business-owner-authorized real dispatch QA test
   (mirroring how 6E2 validated the original delivery flow) before
   production deploy — this phase touches protected financial logic
   directly.
3. **7D — Driver UI**: per-item quantity entry, validation, updated POD
   consent copy. Depends on 7C's API contract.
4. **7E — Admin reconciliation**: derived columns, delivery-attempts
   view, per-attempt POD viewer, Admin remaining-quantity-closure action.
5. **7F — Stock return workflow**: Admin/Godown physical-return
   confirmation UI + the `stock_qty` restoration trigger. Sequenced after
   7E so it has real partial-delivery data to work against.
6. **7G — Accounting/Tally compatibility**: credit note generation
   UI/PDF, Tally export mapping documentation/tooling.

Each phase is independently revertible and low-blast-radius; the single
highest-risk change (quantity-aware financial triggers) is isolated to
its own phase (7C) rather than bundled with UI work.

## Open business decisions (not resolved by this audit)

1. Payment reversal policy when a credit note drops an invoice below
   what's already been paid (refund / credit-forward / negative
   outstanding) — section 12.
2. Whether `PARTIALLY_DELIVERED` should eventually become a real status
   once real operational volume is observed (section 10, Option 1 vs 2).
3. `VehiclePlanService` plan-completion behavior for a stop whose order
   has a real but unresolved partial delivery — needs its own audit
   before 7C (section 12).
4. Exact Admin permission model for the new remaining-quantity-closure
   action and the stock-return confirmation action (likely SUPER_ADMIN-
   only, consistent with existing patterns, but not explicitly decided
   here).
