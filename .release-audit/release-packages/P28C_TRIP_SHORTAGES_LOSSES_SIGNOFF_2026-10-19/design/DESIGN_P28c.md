# P28c — Shortages, loss approval, damaged-goods decisions, corrections, recovery and reconciliation sign-off

**Status: revision 2 (2026-10-19) — owner decisions O1–O8 and Q1–Q3 confirmed; no open business question (§16).** No application code, migration or deployment. Supersedes the P28c
outline in `work/P28_trip_stock_reconciliation_design/DESIGN.md` (§1 steps 7–10, §3.2, §4, §8.3, §14.2, §14.6) where
the two differ. Baseline = production today: P28a + P28b (M12) + P28b1 (frontend). Previews: `preview/` (static,
fictional data). Acceptance checklist: `ACCEPTANCE_CHECKLIST.md`.

## 0. Owner decisions this revision implements (2026-10-19)

| # | Decision |
|---|---|
| O1 | **No direct Write Off.** Goods that did not come back are written off only by **Declare Shortage → Approve Loss** — on the screen **and on the server**, including the existing order-level endpoint. Historical write-offs are preserved as recorded. |
| O2 | The same Super Admin may declare and approve; no delay, no new role. They are **separate actions**, each with quantity review, explicit confirmation and its own recorded reason. The admin's reason is kept separate from the driver's explanation (recorded by the admin). |
| O3 | **Quantity only.** No valuation in P28c; no current purchase price presented as historical cost. Costing deferred. |
| O4 | **Sign-off = physical stock reconciliation only.** Commercial closure / payment shown separately. Preconditions: trip COMPLETED, nothing awaiting or missing, no unresolved inconsistency, no damaged goods awaiting a decision. **Reopen** with mandatory reason and audit history; Reopen required before corrections or recovery after sign-off. Never implies financial settlement. |
| O5 | Damaged goods: **Dispose** or **Return to saleable stock after inspection**; partial decisions and splits allowed within quantity rules. Return to Supplier deferred. Only inspected saleable quantity adds stock, once; disposal never deducts stock again. |
| O6 | **Recovery after an approved loss**: partial recovery, classified saleable or damaged-held; reverse only the recovered loss quantity; only the saleable part adds stock; full history; no duplicate recovery. |
| O7 | Trips completed **before P28b go-live**: no new sign-off; labelled legacy; no backfill; their existing supported return workflows preserved. |
| O8 | Excel terminology aligned with screen and print; "return quantities resolved" kept distinct from final sign-off. |

| Q1 | **Linked recovery even after replacement goods were dispatched.** The original loss and the replacement trip's history are preserved; found goods are a separate recovery linked to the loss: saleable adds stock once, damaged stays outside stock until inspected, cumulative recoveries ≤ the loss, retries / simultaneous requests cannot credit twice; no new deliverable order quantity, no change to the replacement trip's deduction. |
| Q2 | **Historical (pre-P28c) write-offs preserved**, not correctable in P28c; linked recovery allowed with the same limits and protections. Exceptional historical correction = a separately reviewed procedure. |
| Q3 | **Legacy trips**: Declare Shortage → Approve Loss only for existing, identifiable pending-return lines (attempt lines); no invented expected-back records, no backfill; no sign-off. |
| D-1 | A refused correction explains the refusal and preserves the records — it does **not** redirect to a stock adjustment; any exceptional repair is a separately reviewed procedure. |
| D-2 | Reversing stock never consumes stock committed to open orders: the existing availability rule (`Stock::availableFor` = stock − PENDING/APPROVED/PACKED quantities) checked under the product row lock, which order acceptance now takes too (§7). |

Not in P28c: valuation (O3), Return to Supplier (O5), loading confirmation (P28d), any driver-app change (D3), any
change to invoices, payments, credit notes or refunds.

## 1. Quantities per return source, and why nothing is counted twice

A **source** is one attempt line (not accepted at a delivery attempt) or one expected-back row (never attempted,
recorded at Complete Plan) — exactly P28b's two sources. Per source, in the order line's unit:

| Symbol | Meaning | Recorded as |
|---|---|---|
| E | expected back | attempt `rejected_qty`, or expectation `expected_qty` |
| R | received saleable | active `RESTOCK` facts (incl. recovery receipts, §6) |
| G | received damaged (physically back, never saleable on receipt) | active `DAMAGED_RECEIVED` facts (incl. damaged recovery) |
| W | approved loss | active `WRITTEN_OFF` facts (new: only via Approve Loss; historical ones kept) |
| O | not back = E − R − G − W | derived |
| M | missing (declared, under investigation) | min(open declared quantity, O) — §3 |
| Aw | awaiting receipt = O − M | derived |
| Gu / Gd / Gs | damaged undecided / disposed / returned to stock after inspection, with Gu + Gd + Gs = G | `damaged_goods_decisions` (§5) partition G |

**Balance (every source, always):** `E = R + G + W + M + Aw` and `G = Gu + Gd + Gs`.
- M and Aw are two parts of O, never added to R, G or W — "missing" is a label on not-back quantity, not a bucket.
- Gd and Gs are parts of G — a damaged decision re-labels already-received damaged goods; it never changes E, O or W.
- Approve Loss moves quantity from M to W (O falls by the same amount).
- **Recovery never changes the source balance** (§6): it is a separate record linked to a loss fact, so E, R, G, W, M,
  Aw and the re-plan reconsumption that reads them are untouched — found goods cannot become deliverable order quantity
  and a replacement trip's deduction stays exactly as recorded.

**Loss ledger (per loss fact ℓ of quantity w):** `w = Rec_s + Rec_d + U`, where Rec_s / Rec_d = Σ active linked
recoveries (saleable / damaged) and **U = net unrecovered loss** ≥ 0. Recovered damaged splits like any damaged goods:
`Rec_d = Rec_du + Rec_dd + Rec_ds` (awaiting decision / disposed / returned to stock after inspection). Shown separately
everywhere: **Lost (approved) w · Recovered after loss Rec_s + Rec_d · Net lost U**.

**Saleable stock effect (per product):**
`−(dispatch SALE or re-plan RETURN_REDISPATCH) + Σ R + Σ Gs + Σ Rec_s + Σ Rec_ds − Σ RETURN_CORRECTION`.
G, Gd, Gu, W, M, Rec_du, Rec_dd never move stock. Per source, *goods not back in saleable stock* =
`E − R − Gs − Rec_s − Rec_ds = Gu + Gd + M + Aw + U + Rec_du + Rec_dd` — every unit sits in exactly one place: missing
and disposed goods are never counted twice, and recovered goods leave U exactly as they enter Rec_*.

**Line / trip states (screen, print, Excel — same words, §11):**
Awaiting return (Aw > 0) · Missing — under investigation (M > 0) · Damaged — awaiting decision (Gu > 0) ·
**Return quantities resolved** (O = 0 and Gu = 0 on every line; derived, not a sign-off) ·
**Physical stock reconciled — signed off** (explicit action, §8) · Reopened · Inconsistent · Legacy trip (§10).

## 2. Actions (all Super Admin, on Trip Stock Reconciliation)

| Action | Allowed when | Quantity rule | Writes | Saleable stock | Paused by |
|---|---|---|---|---|---|
| Record Receipt (P28b, unchanged) | plan DISPATCHED (attempt lines) or COMPLETED; not signed off | ≤ Aw + M per source | RESTOCK / DAMAGED_RECEIVED facts | +saleable once | RECEIPTS_PAUSED, ALL_PAUSED |
| **Declare Shortage** | plan COMPLETED; not signed off | ≤ Aw | `trip_return_shortages` row | none | ALL_PAUSED |
| **Withdraw Shortage** (unapproved part) | not signed off | ≤ open declared | sets withdrawn qty/reason | none | ALL_PAUSED |
| **Approve Loss** | plan COMPLETED; not signed off | ≤ M of that shortage's source | WRITTEN_OFF fact linked to the shortage | none | ALL_PAUSED |
| **Damaged decision** (Dispose / Return to stock after inspection, split allowed) | not signed off | Σ ≤ Gu of that damaged fact | `damaged_goods_decisions` rows | +inspected saleable once; disposal none | inspection: RECEIPTS_PAUSED, ALL_PAUSED; dispose: ALL_PAUSED |
| **Recovery receipt** (after approved loss or historical write-off) | not signed off (Reopen first) | s + d ≤ net unrecovered U of that loss | `trip_loss_recoveries` row linked to the loss (loss unchanged) | +saleable part once | RECEIPTS_PAUSED, ALL_PAUSED |
| **Correct** (reverse an entry) | not signed off (Reopen first) | whole entry | reversal columns + compensating movement where stock was added | −qty for a reversed stock credit | ALL_PAUSED (and RECEIPTS_PAUSED when it moves stock) |
| **Sign off** | §8 preconditions | — | `trip_reconciliation_signoffs` row | none | ALL_PAUSED |
| **Reopen** | signed off | — | signoff row (REOPEN) | none | ALL_PAUSED |

Every write: reason required (except receipts, whose batch note stays optional as in P28b), a **review step** showing
the quantities and their effect, and an explicit confirmation control; idempotency key + fingerprint; audit row in the
same transaction. Every new write runs on the **trip route** (plan lock); the order-level route keeps receipts only.

## 3. Direct Write Off replaced (O1) — Declare Shortage → Approve Loss (O2)

**Server.** `DeliveryReturnService` stops accepting `WRITTEN_OFF` from *both* receipt entry points:
- order-level `POST /orders/{id}/delivery-reconciliation/returns` with disposition WRITTEN_OFF → **422** "Write Off has
  been replaced: declare a shortage and approve the loss on Trip Stock Reconciliation (trip VP/…)". Dispositions
  accepted there: RESTOCK, DAMAGED_RECEIVED.
- trip receipts already accept only saleable / damaged (unchanged).
- An **exact replay** of a write-off request recorded before P28c (same key + same fingerprint) still returns its
  original result — replay lookup stays before validation, as since 7F1. A new key is refused.
- `WRITTEN_OFF` facts are created **only** by Approve Loss, always with `shortage_id` set.

**Screen.** Receive Rejected Return loses the Write Off option; its help text points to the trip page ("Goods not
back? Declare a shortage on Trip Stock Reconciliation"). **Historical write-offs** stay exactly as recorded and are
shown "Written off before P28c (no shortage declaration)".

**Declare Shortage** (per source, one dialog may cover several lines of the trip):
quantity (≤ Aw; unit rule §12), **driver's explanation** — free text, labelled *"Told to admin by the driver"*
(`explanation_source = TOLD_TO_ADMIN`, D3), **admin's reason** (separate field, required, ≥ 10 characters). Review →
"Declare shortage". Nothing is written off; the quantity reads *Missing — under investigation*.

**Approve Loss** (a separate action, never in the same dialog): shows each open shortage (declared, already approved,
withdrawn, still missing = M), the quantity to approve (≤ M), the original driver explanation and admin reason
(read-only), and a **new approval reason** (required). Review shows "Saleable stock: no change · Not a financial
write-off — quantities only". Confirmation checkbox: *"I confirm these goods are lost. No stock or money changes."*
The same Super Admin may do both (O2); the audit records both users and times.

**Open declared quantity** of a shortage = declared − approved (active WRITTEN_OFF linked to it) − withdrawn.
M per source = min(Σ open declared, O). A later receipt therefore clears M automatically ("recovered before approval");
the declaration stays in history with its recovered quantity shown.

## 4. Shortage history on the trip page

A **Shortages** panel lists every declaration of the trip: source (order, product), declared, approved as loss,
withdrawn, recovered before approval, recovered after approval, still missing — with the driver's explanation and each
reason (declare / approve / withdraw / recover) attributed to user and time. Nothing in it is ever deleted; corrections
and withdrawals appear as further history lines.

## 5. Damaged goods (O5)

A `DAMAGED_RECEIVED` fact of quantity g opens Gu = g. **Damaged decision** dialog per damaged fact (or several):
split into **Dispose** qty and **Return to saleable stock after inspection** qty, each with the unit rule, Σ ≤ Gu;
partial decisions allowed (the rest stays *Damaged — awaiting decision*). Reason required; inspection note required for
the restock part ("inspected by / what was checked").
- Dispose → decision row only. **No stock movement** (the goods never entered saleable stock, so nothing is deducted).
- Return to stock → decision row + **one** `REJECTED_RETURN +qty` movement, its id stored on the decision row; replay of
  the same key returns the same decision and movement.
- Under order + product locks: Σ active decisions of the fact ≤ g. Return to Supplier: deferred.

## 6. Recovery after an approved loss (O6, Q1, Q2) — one mechanism, before or after replacement dispatch

Goods later found for a loss. **Recovery receipt** (trip route of the loss's trip; Reopen first if that trip is signed
off; legacy trips have no sign-off): choose the loss fact (P28c approved loss **or** a historical write-off), enter
recovered **saleable s** and **damaged d** (unit rule each; s + d > 0), receiving godown (default the trip's), reason.
One transaction: plan row → order row → **the loss fact row (FOR UPDATE)** → product row.
1. Under those locks: `Σ active recoveries of ℓ (s + d) + this s + d ≤ w` — else 422 "only U KG of this loss is not yet
   recovered". Two requests for the same loss serialise on the loss fact row; the second re-reads Σ and is refused if
   it would exceed w. Idempotency key + fingerprint: an exact retry returns the original recovery, same key with other
   content → 409.
2. Insert one `trip_loss_recoveries` row (s, d, `after_redispatch` = the loss had active reconsumption allocations at
   that moment — informational only). If s > 0: **one** `REJECTED_RETURN +s` movement (reference = trip, loss, recovery
   id), its id on the row.
3. The loss fact is **never reversed or altered**, its source balance is unchanged, no allocation, no replacement-trip
   movement and no order quantity is touched. U falls by s + d.
4. d > 0 opens damaged-awaiting-decision on the recovery (Rec_du = d) — decided like any damaged goods (§5); only the
   inspected part adds stock, once; disposal moves nothing.
"Recovered after replacement dispatch" is shown when `after_redispatch` is set, so the history explains why the order
was also re-supplied. Historical write-offs (shortage_id NULL) take the same path (Q2).

## 7. Corrections — guards per entry type (D-1, D-2)

Corrections never delete: reversal columns are set, a compensating `RETURN_CORRECTION −q` is posted only where stock was
added, and the correct entry can then be recorded. Every correction: reason required, plan → orders → loss/decision row
→ products locks, idempotent; refused when the trip is **signed off** (Reopen first), the order is CANCELLED, or
recovery mode pauses it (§12). **A refusal explains why and changes nothing; the app does not suggest a stock adjustment
— an exceptional repair is a separately reviewed procedure.**

**Availability guard (stock-reducing corrections)** — the earlier approved rule, using the existing reservation model:
lock the product row (`SELECT … FOR UPDATE` — the row dispatch, re-plan reconsumption and every stock movement update),
then require `Stock::availableFor(product) = stock_qty − Σ quantity of PENDING/APPROVED/PACKED order lines ≥ q`; then
`Stock::decrease()` (atomic, `stock_qty ≥ q`). A reversal therefore never consumes stock promised to orders already
recorded, and two simultaneous stock-reducing corrections or a correction and a dispatch serialise on that row.
**Order acceptance takes the same lock (P28c, 2026-10-20).** Reproduced before the fix with separate connections
(`evidence/race_correction_vs_order_BEFORE_fix.log`): both interleavings (correction first / order first) left stock 2,
reserved 9, available −7 — the order was accepted, approved and packed; only dispatch refused it later ("needs 9 … only 2
in stock"), so the requirement was violated at acceptance even though stock never went negative. Fix (smallest): order
creation (`OrderService::create`) locks the ordered products' rows in id order before its existing availability check —
one locked read, no other change to order entry. After the fix the side that commits second is refused at its own
availability check; two simultaneous orders for the last stock also serialise (`evidence/race_correction_vs_order_AFTER_fix.log`,
test section L).
**Redispatch guard:** refused when the fact has active reconsumption allocations, or when the order is on a later trip
that is PLANNED or DISPATCHED (the goods are spoken for by that trip).

| Entry corrected | Effect | Refused when (besides the general rules) |
|---|---|---|
| Saleable receipt (RESTOCK) q | reverse fact; −q | redispatch guard; availability guard |
| Damaged receipt (DAMAGED_RECEIVED) | reverse fact; no movement | active damaged decision on it (correct the decision first); redispatch guard |
| Damaged decision — Dispose | reverse decision (back to awaiting decision); no movement | — |
| Damaged decision — Return to stock after inspection q | reverse decision; −q | availability guard |
| Approved loss (P28c) | reverse fact; quantity returns to Missing (its shortage reopens) | an active recovery is linked (correct the recovery first); redispatch guard |
| Historical write-off (before P28c) | **not correctable** (Q2) | always |
| Linked recovery (s, d) | reverse recovery; −s if s > 0 | an active damaged decision on its d (correct it first); availability guard for s |
| Shortage declaration | **Withdraw** the open (unapproved, unrecovered) part, reason required | — |
| Sign-off | not corrected — **Reopen** | — |

## 8. Sign-off and Reopen (O4)

**Sign off** (trip route; plan lock, then every order row of the trip): allowed only when
1. plan COMPLETED and completed **after** P28b go-live (O7);
2. for every line: Aw = 0, M = 0, Gu = 0, recovered damaged awaiting decision Rec_du = 0, no inconsistency (the read
   model's `INCONSISTENT` state or a failed invariant);
3. writes not ALL_PAUSED.
Records `SIGN_OFF` (user, time, optional note, **fingerprint of every return fact, decision and shortage of the trip**)
and caches `vehicle_plans.stock_reconciled_at/by`. Shown as **"Physical stock reconciled — signed off 19 Oct by …"**
with the fixed line "This confirms physical stock only. It is not a financial settlement." Payment, closure and credit
notes are shown beside it, unchanged (§9).

While signed off, every P28c / P28b write on that trip's sources is refused with "Reopen the reconciliation first":
receipts (nothing is pending anyway), shortages, losses, decisions, recovery, corrections.

**Reopen**: mandatory reason (≥ 10 characters) and confirmation; records `REOPEN`; clears the cache; history keeps every
sign-off and reopen (who, when, why, fingerprint). Signing off again requires the preconditions again.

## 9. Commercial versus physical — Close Remaining, credit notes, payments, re-planning

Two independent tracks, as today in P28b:
- **Close Remaining Quantity** (`partial_delivery_closures`) answers *"will the customer still get this?"* It reduces the
  order's remaining quantity and enables a credit note. It **never** changes a return source: E, R, G, W, M, Aw are
  computed from return facts only (verified: the trip read model reads no closure; `closeRemaining()` checks remaining
  quantity, not returns). Closing a line with goods still awaiting return leaves them **Awaiting return** on the trip,
  and the trip cannot be signed off until they are received, declared missing and approved as loss, or classified.
- **Credit notes** are computed only from closed quantity (`CreditNoteService`: "permanently closed quantity comes ONLY
  from partial_delivery_closures"). Issuing one does not resolve any physical return; receiving goods does not issue one.
- **Approve Loss** does not close the order, issue a credit note, charge anyone or touch outstanding.
- **Payments / outstanding** unchanged.
- **Re-planning** (D2): Release for Re-planning is unchanged from P28b; adding the released order to a new trip stays
  refused while a source of the order has O > 0 — Missing counts as not resolved. Damaged held and approved loss count as resolved (as in P28b), so replacement goods are deducted once by
  the existing reconsumption rule.
- The trip page shows a separate **Commercial status** panel per order (read-only, existing data): delivered, closed,
  credit-note quantity issued, payment status. Its wording never uses "resolved" or "reconciled".

## 10. Older trips (O7)

Trips completed before P28b go-live (`completed_at < go_live_at`): header **"Legacy trip — completed before trip
reconciliation (go-live 18 Oct 2026)"**; no expectations backfilled; **no Sign off** offered. Their attempt-line goods
keep the supported paths: Receive Rejected Return (saleable / damaged held) on the order and trip pages, Close Remaining,
Release. Because O1 removes direct Write Off everywhere, **Declare Shortage → Approve Loss is offered only for existing,
identifiable pending-return lines** — attempt lines with recorded not-accepted quantity still pending (Q3). No
expected-back row is created, nothing never-attempted becomes declarable (it stays a calculation, D4), and the server
refuses a shortage on any other quantity. Linked recovery of their losses and of their historical write-offs (Q2),
damaged decisions and corrections apply as on any trip. **No sign-off.**

## 11. Reports and wording (O8)

Screen, print and Excel use the same words. Excel (`TripStockReconciliationController::stateLabel`, sheet headers):

| State | Screen / print / Excel |
|---|---|
| DELIVERED | Delivered |
| AWAITING_RETURN | Awaiting return |
| MISSING (new) | Missing — under investigation |
| DAMAGED_UNDECIDED (new) | Damaged — awaiting decision |
| ACCOUNTED | Resolved (tooltip/print note as P28b1) |
| ON_VEHICLE | Trip in progress |
| NOT_ATTEMPTED | Not attempted |
| trip derived | Return quantities resolved |
| trip signed off | Physical stock reconciled — signed off (date, by) — "not a financial settlement" |
| legacy | Legacy trip — completed before trip reconciliation |

New columns (screen, print, Excel): Missing · Lost (approved) · Recovered after loss · Net lost · Damaged: awaiting
decision / disposed / returned to stock after inspection. No value columns (O3). Excel gains a **History** sheet (shortages, approvals, decisions,
recoveries, corrections, sign-off / reopen with reasons) and keeps P28b's unit and rounding rules.

## 12. P28b controls preserved

- **Precision**: every quantity (receipt, shortage, loss, decision split, recovery split, correction) obeys
  `units.decimal_places`. The approved exception is unchanged and applies per source: an entry finer than the unit is
  accepted only if that same source's recorded quantity or an earlier active entry of it is fractional, the request
  resolves exactly the source's remaining quantity for that action, with at most one off-precision entry, never above
  it. Another source's history never qualifies.
- **Locking**: plan row → orders (id asc) → products (id asc); sign-off/reopen take plan then all order rows of the trip,
  so they serialise with every write, including order-level receipts (which lock the order).
- **Retries**: idempotency key + request fingerprint on every row written; replay before validation; same key with
  different content → 409; bounded deadlock retry.
- **Recovery mode** (`trip_reconciliation_control`, tool 7 — unchanged values, shared-lock pause barrier as in P28b):

  | Action | ACTIVE | RECEIPTS_PAUSED | ALL_PAUSED |
  |---|---|---|---|
  | Record Receipt (trip or order route) — stock + | ✓ | ✗ | ✗ |
  | Linked recovery — stock + (even if only damaged) | ✓ | ✗ | ✗ |
  | Damaged decision containing a return to stock — stock + | ✓ | ✗ | ✗ |
  | Correction posting RETURN_CORRECTION — **stock −** | ✓ | ✗ | ✗ |
  | Damaged decision dispose-only; correction without movement | ✓ | ✓ | ✗ |
  | Declare / withdraw shortage; approve loss | ✓ | ✓ | ✗ |
  | Sign off | ✓ | ✗ (a pause means "being checked") | ✗ |
  | Reopen | ✓ | ✓ | ✗ |
  | Complete Plan, Release by expectation (P28b) | ✓ | ✓ | ✗ |
  | Reads, screens, print, Excel, cancellation guard | ✓ | ✓ | ✓ |

  Every P28c write reads the control row with the shared lock inside its transaction, so a pause waits for writes in
  flight and later writes are refused with nothing recorded.
- **Cancellation guard**, manual-status rule, legacy cancellation exception (DISABLED) — unchanged.
- **Rollback**: code rollback only with ALL_PAUSED and **zero P28c records** (shortages, decisions, sign-offs, loss or
  recovery facts, RETURN_CORRECTION movements); otherwise recovery mode + fix forward. Earlier rollback scripts that
  would restore P28c's files are retired by the P28c package.

## 13. Data model — migration M13 (additive, re-runnable, guarded)

```
trip_return_shortages
  id, tenant_id, vehicle_plan_id, order_id, order_item_id, product_id, source_id, source_type ENUM('ATTEMPT_LINE','EXPECTATION'),
  declared_qty > 0, driver_explanation VARCHAR(500) NOT NULL, explanation_source ENUM('TOLD_TO_ADMIN') NOT NULL,
  admin_reason VARCHAR(500) NOT NULL, declared_by_user_id, created_at, idempotency_key, request_fingerprint,
  UNIQUE(tenant_id, idempotency_key, source_id)
trip_shortage_withdrawals         id, tenant_id, shortage_id, qty > 0, reason, actor_user_id, created_at, idempotency_key, request_fingerprint
delivery_rejection_returns        + shortage_id NULL  (every NEW WRITTEN_OFF must carry it — BEFORE INSERT trigger
                                                       trg_drr_loss_needs_shortage; historical rows untouched)
                                  + correction_movement_id NULL (RETURN_CORRECTION of a reversed RESTOCK)
trip_loss_recoveries
  id, tenant_id, loss_fact_id (a WRITTEN_OFF fact), source_id, vehicle_plan_id, order_id, order_item_id, product_id,
  saleable_qty ≥ 0, damaged_qty ≥ 0 (sum > 0), reason, receiving_godown_id, after_redispatch TINYINT,
  stock_movement_id NULL, actor_user_id, created_at, reversed_at/by/reason, correction_movement_id NULL,
  idempotency_key, request_fingerprint, UNIQUE(tenant_id, idempotency_key)
damaged_goods_decisions
  id, tenant_id, vehicle_plan_id, order_id, product_id, damaged_fact_id NULL | recovery_id NULL (exactly one),
  damaged_ref (stored = COALESCE of the two), decision ENUM('DISPOSED','RESTOCKED_AFTER_INSPECTION'), qty > 0,
  reason, inspection_note NULL, stock_movement_id NULL, actor_user_id, created_at, reversed_at/by/reason,
  correction_movement_id NULL, idempotency_key, request_fingerprint, UNIQUE(tenant_id, idempotency_key, damaged_ref, decision)
trip_reconciliation_signoffs
  id, tenant_id, vehicle_plan_id, action ENUM('SIGN_OFF','REOPEN'), note, actor_user_id, created_at, facts_fingerprint CHAR(64),
  idempotency_key, request_fingerprint, UNIQUE(tenant_id, idempotency_key)
vehicle_plans                     + stock_reconciled_at NULL, stock_reconciled_by_user_id NULL (cache of the last SIGN_OFF)
stock_movements.type              + 'RETURN_CORRECTION' appended to the ENUM (negative quantity only; a VARCHAR test column is left as is)
schema_migrations                 + 2026_10_19_trip_shortages_losses_signoff.sql
```
Historical rows unchanged (historical WRITTEN_OFF keep `shortage_id` NULL). Rollback SQL refuses once any P28c row or
RETURN_CORRECTION movement exists. P28b code ignores the new tables (verified in rehearsal): installing M13 first is safe.

## 14. Worked examples

Notation per line: E | R | G (Gu/Gd/Gs) | W | M | Aw — and per loss: w | Rec_s + Rec_d (Rec_du/dd/ds) | U. KG = 2 decimals.

### 14.1 Main example — SO-X, 10 KG Rice on trip VP-Y (completed after go-live)
| # | Action | Line | Loss ledger | Stock |
|---|---|---|---|---|
| 0 | Dispatch 10; 6 delivered, 4 not accepted | 4 \| 0 \| 0 \| 0 \| 0 \| 4 | — | −10 |
| 1 | Receipt 2 saleable + 1 damaged | 4 \| 2 \| 1 (1/0/0) \| 0 \| 0 \| 1 | — | −8 |
| 2 | Declare shortage 1 (driver: "bag fell at stop 3"; admin: "vehicle being searched") | 4 \| 2 \| 1 (1/0/0) \| 0 \| 1 \| 0 | — | −8 |
| 3 | Approve loss 1 ("searched, not found") | 4 \| 2 \| 1 (1/0/0) \| 1 \| 0 \| 0 | 1 \| 0 \| U 1 | −8 |
| 4 | **Branch: damaged split** — 0.60 back to stock after inspection, 0.40 disposed | 4 \| 2 \| 1 (0/0.4/0.6) \| 1 \| 0 \| 0 | 1 \| 0 \| U 1 | **−7.40** |
| 5 | Sign off | resolved | | −7.40 |
Check: not in stock 7.40 = delivered 6 + disposed 0.40 + net lost 1.

### 14.2 Recovery after sign-off, before replacement dispatch (continues 14.1)
| # | Action | Line | Loss ledger | Stock |
|---|---|---|---|---|
| 6 | Recovery 0.70 + 0.30 → **refused: "signed off — Reopen first"** | unchanged | | −7.40 |
| 7 | Reopen ("lost bag found at godown") | | | −7.40 |
| 8 | Recovery 0.70 saleable + 0.30 damaged (linked to loss) | unchanged: 4 \| 2 \| 1 \| 1 \| 0 \| 0 | 1 \| 0.70 + 0.30 (0.30/0/0) \| U 0 | **−6.70** |
| 9 | **Branch: dispose** the 0.30 recovered damaged | unchanged | Rec_d (0/0.30/0) | −6.70 |
| 10 | Sign off again | | | −6.70 |
Check: not in stock 6.70 = delivered 6 + disposed 0.40 + recovered-then-disposed 0.30 + net lost 0. If step 9 had been
*return to stock after inspection*: −6.40 (= 6 + 0.40). The line's balance never changed (the loss record stays 1 KG);
the loss ledger shows original 1 · recovered 1 · net lost 0.

### 14.3 Partial recovery, before and after replacement dispatch (Q1)
SO-Z, 5 BAG Atta, all 5 not accepted; received 2; declared and approved loss 3 → line 5 \| 2 \| 0 \| 3 \| 0 \| 0, U = 3; stock −5 + 2 = −3.
| # | Action | Loss ledger 3 \| Rec \| U | Stock | Replacement trip |
|---|---|---|---|---|
| a | Partial recovery 1 saleable (before re-plan) | 3 \| 1 + 0 \| 2 | −2 | — |
| b | Order released and re-planned; replacement trip dispatched: existing reconsumption deducts the 5 resolved BAG once (allocations on the 2 RESTOCK + 3 WRITTEN_OFF facts) | unchanged | −7 | −5 RETURN_REDISPATCH |
| c | Recovery 1 saleable + 1 damaged (after replacement dispatch → `after_redispatch`) | 3 \| 2 + 1 \| 0 | −6 | **unchanged** (no allocation, no movement, order quantity unchanged) |
| d | Further recovery 1 → **refused: only 0 BAG of this loss is not yet recovered** | | −6 | |
| e | Damaged 1 BAG: inspection → return to stock 1 | Rec_d (0/0/1) | −5 | |
Check: first trip −5 +2 (receipt) +1 (a) +1 (c) +1 (e) = 0 net from that trip's goods (all 5 BAG back in stock); the
replacement trip's −5 is its own delivery. Nothing counted twice; the original loss record still reads 3 BAG.

### 14.4 Repeated and concurrent recoveries
Loss w = 2 KG, U = 2. (i) Same request sent twice with one key (double tap) → one recovery, stock +once, both answers
200. (ii) Same key, different quantity → 409. (iii) Two requests with different keys at the same moment, 1.5 KG each →
they serialise on the loss fact row: one succeeds (U = 0.5), the other is refused (1.5 > 0.5); stock credited once.
(iv) Three requests of 0.5, 0.5, 1.5 simultaneously → any order that keeps Σ ≤ 2 succeeds; the rest refused; Σ ≤ 2 always.

### 14.5 Damaged recovery, then inspection or disposal
Recovery 0 saleable + 1 BAG damaged → stock unchanged; line "Damaged — awaiting decision" (recovered); sign-off refused.
Decision split for a 2 BAG damaged recovery: 1 return to stock (+1 once) and 1 dispose (no movement); a second identical
decision request with a new key → refused (nothing left awaiting decision). Correcting the return-to-stock decision
later → −1 if `available ≥ 1`, else refused with the availability reason.

### 14.6 Corrections when stock is committed or goods were redispatched
Rice: stock 31.20 KG, open orders (PENDING/APPROVED/PACKED) hold 30.00 → available 1.20.
- Correct a 2 KG saleable receipt → **refused**: "Reversing 2.00 KG would use stock promised to open orders (available
  1.20 KG). Nothing was changed." No stock-adjustment suggestion; the records stay as they are.
- Correct a 1 KG receipt → allowed: −1 under the product lock; available 0.20.
- A receipt fact whose goods went out on a replacement trip (active allocation), or whose order is on a later PLANNED /
  DISPATCHED trip → **refused**: "These goods are allocated to trip VP/…; nothing was changed."
- An approved loss with a linked recovery → refused until the recovery is corrected; a historical write-off → never (Q2).

### 14.7 Legacy pending returns, no backfill
Legacy trip VP/00007 (completed before go-live): SO/00165 attempt line 1 BAG not accepted and still pending; another
order on it never attempted 2 BAG (a calculation). Declare shortage 1 BAG on the attempt line → allowed; approve loss →
allowed; recovery later → allowed. Declare on the never-attempted 2 BAG → **refused** ("no recorded pending-return line;
nothing was created"); no `trip_return_expectations` row is ever written for the trip; Sign off → refused (legacy).

## 15. Rollout outline (when approved)
One package P28c: M13 → backend → frontend, capability-flagged screens, P28b tool pattern (preflight fresh compare,
verified backup, explicit 644 modes, HTTP checks, server check, recovery mode, rollback only with zero P28c records),
rehearsal on a clone with real P28b records, owner approval wording.

## 16. Business decisions

All decisions are taken: O1–O8 (2026-10-19), Q1–Q3 and design points D-1 / D-2 (2026-10-19). **No open business question
remains.** Implementation choices made in this revision (not business decisions): recovery is always a linked record
(§6) because adding receipt facts to a resolved source would break the re-plan reconsumption invariant; shortages are
declared only on COMPLETED trips; sign-off is refused during RECEIPTS_PAUSED.
