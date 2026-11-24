# Legacy cancellation exception — owner decision 2026-10-14: KEEP DISABLED

**What it is.** One narrow exception to P28b's cancellation guard, for orders that went out on a vehicle trip that was
**completed before P28b went live**. For those trips no expected-return record exists (decision D4: no backfill), so the
goods cannot be received on Trip Stock Reconciliation. With the exception **enabled**, such an order may be cancelled —
which puts its **whole ordered quantity** back into stock in one step — after an admin confirms the goods were counted and
are physically back, and gives a reason. **The owner decided on 2026-10-14 to keep it disabled**; the package ships it
disabled and the deployment does not run step 7. Section 0 lists exactly what remains for those orders.

## 0. With the exception DISABLED — exactly what remains for an order on a trip completed before go-live

Applies to an order still DISPATCHED (or OUT_FOR_DELIVERY) whose vehicle trips were all completed before the recorded
go-live. It is **not** "exactly as before P28b": cancellation and the manual status buttons changed.

| Action | Available? | What it does to stock |
|---|---|---|
| Cancel | **No** — refused by the server (before P28b it restored the full quantity without a count) | — |
| Manual "Out for Delivery" / "Delivered" | **No** — refused by the server (`OrderService::tripStatusRefusal`, new) | — |
| Trip Stock Reconciliation → Record Receipt, Receive Rejected Return | **Only for not-accepted quantity on an attempt line** (attempted stops). Goods of a stop that was **never attempted** have no source record (no backfill, D4) — **there is no receipt path for them** | attempt lines: saleable + once (REJECTED_RETURN) |
| Release Remaining for Re-planning | **Yes**, straight from DISPATCHED (the action records the status step) | none. The order joins a later trip; on that dispatch nothing is deducted again (pre-P28b carry-over), which matches the physical goods only if the same goods go out again |
| Close Remaining Quantity (+ credit note) | **Yes**, straight from DISPATCHED | none. It records a permanent shortfall; it does **not** put goods back into stock. If the goods are physically in the godown, saleable stock stays lower than the shelf |
| Products → stock adjustment (existing, Super Admin) | Yes, as always | a general adjustment, **not** a receipt: not linked to the order or the trip, not shown on Trip Stock Reconciliation |
| Viewing (trip view, order card, Excel) | Yes | unattempted quantity is shown as a calculation, "no return record" |

So with the exception disabled there is **no way inside P28b to put physically returned, never-attempted pre-go-live
goods back into saleable stock against the order**; the choices are to send them out again (Release), or to close the
order and correct stock separately with a general stock adjustment. While recovery mode is ALL_PAUSED, Release / Close
from DISPATCHED wait as well.

It is a separate decision from P28b itself: P28b can be deployed with it disabled. Enabling it later is one logged
server command: `bash tools/7_reconciliation_mode.sh legacy-exception enable "<your approval reference>"`.

## 1. Exact eligibility (all decided on the server, under the order's row lock)

`OrderService::cancellationGuard()`; every input below is server-side. The client supplies only the confirmation tick and
the reason text; neither can make an ineligible order eligible (tested: a P28b-managed order with the tick → refused).

| # | Rule | Source of truth |
|---|---|---|
| 1 | The order is DISPATCHED or OUT_FOR_DELIVERY and has at least one dispatched vehicle trip | `orders.status`, `vehicle_plans.dispatched_at` |
| 2 | **Every** dispatched trip of the order is COMPLETED | `vehicle_plans.status` |
| 3 | None of them was completed under P28b | `vehicle_plans.trip_returns_recorded_at IS NULL` (set only by P28b's Complete Plan, in the same transaction that writes the expected returns) |
| 4 | **Every** one was completed **before the recorded go-live** | `vehicle_plans.completed_at < trip_reconciliation_control.go_live_at` — written once by `tools/4_install_backend.sh` at the moment the P28b backend is installed, never by the app, never by a client. No go-live recorded → no exception for anyone (fail closed). A trip completed at/after go-live without a P28b record (would indicate a fault) → refused, "ask for it to be checked" |
| 5 | The order is not on any newer plan that is not yet dispatched (or out on one) | `vehicle_plan_orders` + `vehicle_plans` |
| 6 | Nothing pending return on an attempt line | `DeliveryReturnService::pendingTotalForOrder()` |
| 7 | Nothing delivered, no return record, no closure (the existing P26 rule) | `delivery_event_items`, `delivery_rejection_returns`, `partial_delivery_closures` — checked in the guard (so the screen never offers a cancel that will fail) **and again** in `transition()` |
| 8 | No payment (existing rule: reverse payments first) and no issued credit note | `payments` (unreversed), `credit_notes` (ISSUED) |
| 9 | The exception is ENABLED and recovery mode is not ALL_PAUSED | `trip_reconciliation_control` |

Then the request must carry `physicalReturnConfirmed = true` **and** a reason of at least 10 characters; otherwise 409 /
422 and nothing changes.

## 2. What is recorded

In the **same database transaction** as the cancellation (not the best-effort audit helper — if the audit insert fails,
the cancellation fails):
* `audit_logs` action `order_cancelled_legacy_physical_return_confirmed`: the admin (user id), the reason, the trips, the
  go-live cut-off, and the exact lines restored (product, quantity, unit);
* the order's status history: the reason + "[Confirmed by admin: goods counted and physically back at the godown]";
* `orders.cancel_reason`, and one `RETURN` stock movement per order line ("Order cancelled after dispatch").

## 3. Cannot restore twice, cannot apply to a new trip

* Stock left once (deducted at dispatch) and is restored once: the cancel locks the order row, CANCELLED is terminal, and a
  second request finds a cancelled order. Tested with two **simultaneous** cancels from separate connections: one 200,
  one refused, exactly one RETURN movement.
* A trip dispatched or completed after go-live always fails rule 3 or 4; an order moved to a newer plan fails rule 5.
  Trips completed under P28b are reconciled by receipt, never by this exception.
* After a cancellation no receipt can be recorded against the order (P26 rule G2).

## 4. How are physical quantities verified? — they are not counted by the system

The cancellation restores the **entire** ordered quantity. The system checks that nothing was delivered, returned or
closed, so the whole quantity that left at dispatch is what is restored — but it **cannot know** whether all of it is
physically in the godown. The protection is the admin's explicit attestation: the dialog lists exactly what will be put
back (e.g. "Rice +3.000 KG"), the box reads "I have counted these goods at the godown: all of them are physically back",
a reason is mandatory, and all of it is audited. **If any of the goods are not back, the exception must not be used**:
use Close Remaining Quantity (records the shortfall; stock is not increased) or Release for Re-planning — both start
from DISPATCHED — and correct stock through a general stock adjustment if needed (§0).

Scale: the preflight prints how many orders the exception could ever apply to (`INFO orders the legacy cancellation
exception could apply to`); the set can only shrink after go-live.

## 5. Options for your decision

| Option | Effect |
|---|---|
| **A. Keep DISABLED** — **chosen 2026-10-14** | §0: no cancellation; Release or Close from DISPATCHED; no stock is restored for never-attempted pre-go-live goods. |
| **B. ENABLE** | Admin may cancel such orders with the counted-goods confirmation and reason above; audited; whole order, once. |
| B can be switched off again at any time (`legacy-exception disable "<why>"`), logged. |

Approval wording for B (separate from the P28b deployment approval):
> **I approve enabling the P28b legacy cancellation exception on sadms.shop as described in LEGACY_CANCELLATION_EXCEPTION.md (orders whose vehicle trips were all completed before the recorded P28b go-live; admin confirmation of counted goods and a reason; audited).**

## 6. Pre-go-live never-attempted goods — handling policy (for the owner's review)

**The gap.** Goods of a stop that was never attempted on a trip completed **before** P28b go-live have no trip-linked
receipt path in P28b (no backfill, D4). With the cancellation exception disabled:
* **Release for Re-planning is consistent on its own**: those goods left stock once, at the original dispatch, and were
  never credited back; the next dispatch deducts nothing (pre-P28b carry-over). Stock is right **if the same goods go
  out again**.
* **Close Remaining Quantity leaves stock too low** if the goods are physically back (closure records a shortfall).
* **A general stock adjustment followed by Release is NOT an acceptable workaround**: the adjustment credits the goods
  and the re-dispatch then deducts nothing → stock overstated by that quantity. It is not recommended anywhere in this
  package, and the report below flags manual adjustments on the affected products.

**Step 0 — find out whether this matters (read-only, run only with the owner's authorisation).**
`bash tools/0_legacy_unattempted_report_readonly.sh` (and `--detail`) on the server, before deployment. It uses Complete
Plan's own formula, one read-only transaction, 30 s per statement, no names, and reports:
`A` open (the gap) · `B` released (carry-over) · `C` closed · INFO pending attempt lines, manual adjustments since.
Steps 1 and 6 run it again and **stop if A > 0** unless `LEGACY_OPEN_ACKNOWLEDGED=<A>` records the owner's decision
(step 6 catches a trip completed during the deployment window). Tested on fictional data only
(`evidence/legacy_report_on_fictional_data.log`).

**Decision by result.**
| Result | Handling |
|---|---|
| **A = 0** | Record the result; nothing else is needed — every trip completed after go-live is covered by P28b. The gap has no practical effect. |
| **A > 0, every listed order will be delivered** | Release for Re-planning from DISPATCHED (already in P28b). No stock action. Acknowledge with `LEGACY_OPEN_ACKNOWLEDGED`. |
| **A > 0, some goods are back and will not go out** | Use the **legacy counted return** below (built and tested only after your approval of this design); until then leave those orders as they are — do **not** Close them and do **not** adjust stock. |

**Proposed path — "legacy counted return" (NOT built; for review).** One explicit admin action per order line, on the
order's Delivery Reconciliation card, only for category A or C lines:
1. Eligibility re-checked on the server under the order row lock: the trip was completed before the recorded go-live
   with no P28b record; the order is DISPATCHED / OUT_FOR_DELIVERY (or closed, category C), not CANCELLED / DELIVERED, not
   released, not on a newer plan; the line's never-attempted quantity U = planned on that trip − delivered − not accepted
   is > 0. Nothing is created for any other order — no batch, no automatic backfill.
2. The admin enters the **counted** saleable and damaged quantities (each ≤ U, whole-unit rule), a reason and the
   confirmation "counted at the godown". No loading confirmation is created or implied.
3. In one transaction: a `trip_return_expectations` row is written **at that moment** with a distinct basis
   `LEGACY_COUNTED_BY_ADMIN` (shown as "counted by admin after go-live — trip completed before P28b", never as a
   completion record), and the counted quantities are recorded through the existing receipt core (saleable → one
   `REJECTED_RETURN` movement; damaged → held). An audit entry (admin, reason, trip, go-live, U, counted lines) is written
   in the same transaction. Recovery mode pauses it like any receipt.

**Why it cannot credit stock twice.** The goods were deducted once (original dispatch) and never credited: the order
cannot be cancelled (exception disabled; once a return record exists, P26's rule refuses the cancel as well), no
attempt-line receipt exists for never-attempted goods, and a general adjustment is not part of the path.
`UNIQUE(vehicle_plan_order_id, order_item_id)` allows one record per trip line; the receipt core's pending limit
(U − active records), idempotency key and fingerprint stop a second credit, including two admins at once (order row
lock). A closure does not credit stock, so count + Close is correct.

**Why re-dispatch deducts correctly.** Once the line has a counted record, it is no longer pre-P28b carry-over: the
existing re-plan rule deducts the restocked quantity again when the order is dispatched on its next trip, exactly once
(and replaces damaged-held goods from saleable stock), as for P28b-recorded goods. If an order is only released (no
count), nothing was credited and nothing is deducted. The two cases cannot mix on one line: a count after a release is
refused (rule 1).

**Readiness.** P28b is ready for approval **on condition of the step 0 result**: A = 0, or every A order to be
re-delivered (Release). If any A goods are back and will not go out, the counted-return path above must be approved,
built and tested before go-live (or those orders held untouched until it is).

**Production result (2026-10-15):** the report found one open order, SO/2026-27/00318 — a software test; the owner
confirmed no goods left the godown and cancelled it through the normal Super Admin Cancel (before P28b, exception
disabled). Verified read-only; the report now shows A = 0, B = 0, C = 0. The "legacy counted return" path is not needed
and was not built.
