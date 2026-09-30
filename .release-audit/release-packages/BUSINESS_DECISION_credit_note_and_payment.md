# Owner decision: credit notes vs payments

Status: **DECIDED 2026-09-25 — minimal in-system refund register.** Implemented locally as release package
`P11_refund_register`; **not deployed** (production deployment, migrations and financial transactions remain
unapproved). The history of how this was reached is kept below, unedited, because the numbers in it are the
evidence the decision was made on.

## The decided policy (owner, 2026-09-25)

Excess payments created by credit notes are handled by **recording completed external refunds in SADMS**:

* **A credit note can create an amount owed back to the customer.** This is a normal, expected outcome —
  not an error state.
* **That amount remains "Refund due"** until an authorized user records an actual completed payout.
  Nothing marks a refund complete merely because a credit note was issued; the remaining refund due is
  always *derived* from the financial records, never set by hand.
* **Actual refunds are made manually, outside SADMS, by cash or bank transfer.** SADMS records that a
  payout already happened and shows what is still owed. **No payment gateway is integrated and no transfer
  is ever initiated by the application.**
* **Partial refunds are supported** — a refund due may be paid out across several payouts, each recorded
  separately with its own date, method and reference.
* **Refunds remain linked to the same tenant, retailer and order/invoice**, with the relevant credit-note
  linkage recorded.
* **No automatic transfers between orders and no customer-credit carry-forward.** One order's excess never
  offsets another order's genuine debt.
* **Original valid payment receipts remain intact. A refund is NOT a reversal of the original receipt** —
  the payment row is never edited, never reversed, and `orders.paid_amount` is never redefined to hide an
  excess. The two facts (money received, money paid back) are recorded separately, as they actually happened.
* **Completed refund records are never silently edited or deleted.** A recording mistake is fixed through a
  narrow, audited correction that keeps the original entry visible and does not pretend to move money: the
  mistaken row is marked corrected (excluded from every total) and, where a real payout still needs the
  right figures, a new row is written linked back to the one it replaces.

Balance model now in force (one authoritative calculation, `OrderFinancialPosition.php`, shared by the read
screen and every write-time validation):

```
Net invoice        = original invoice − valid (ISSUED) credit notes
Net money retained = active (non-reversed) payments − completed (non-corrected) refunds
Outstanding        = max(net invoice − net money retained, 0)
Refund due         = max(net money retained − net invoice, 0)
```

**Known limitation, stated plainly:** this controls records *inside* SADMS. It cannot prevent someone
independently sending cash or a bank transfer twice. The duplicate-reference check catches a duplicate
*entry*, not a duplicate *payout*.

**Not implemented, deliberately** (neither was authorized, and both remain open options): customer-credit /
advance-balance carry-forward, and allocation of an excess to another open order.

**Where the same calculation now applies (2026-09-26 audit of the P11 implementation):** the credit-note card,
the refund write-path validation, the Order Detail payment card (once a credit note or refund exists), the
Payment/Collection Summary report, and retailer credit exposure (credit-limit gate, retailer dashboard, New
Order screen) all treat money paid back as reducing money retained, per order, with no cross-order offset.
Before this audit the last three ignored refunds and would have understated a retailer's debt after a
payment reversal — fixed in P11. `orders.paid_amount`, payment receipts, invoices and credit notes are never
changed by a refund.

**2026-09-26 focused corrections (owner-directed, implemented locally in P11 rev. 3, not deployed):**
* **Payout reference required** — cash-voucher number for cash, transaction reference for bank; never generated
  by SADMS. The same payout (normalized reference) can be counted only once per tenant; separate partial payouts
  carry their own references; correcting a record keeps its genuine reference and never counts twice.
* **Payment limit enforced by the server** — a payment above the collectible amount (net invoice − money
  retained) is refused, under the order lock. Before invoicing, advances follow the original rule (up to the
  order total). This replaces the earlier gross-total cap noted on 2026-09-26.
* **Rounding basis settled** — once invoiced, the issued invoice total is the billing basis for every balance,
  limit and payment status. The 35 historical round-off orders are not rewritten: 29 open orders become
  collectible at ₹0.20–0.40 less than their order total, 3 at ₹0.40–0.50 more (net −₹8.10 across all open
  outstanding); 3 are cancelled.
* **Recovery once refunds exist** is a refund-mutation kill switch plus fix-forward — never a rollback to
  refund-unaware code (see `P11_refund_register/MANIFEST.md`).
* **P11 deployed to production 2026-09-26** (owner GO; invoice-based rounding accepted, −₹8.10 aggregate).
* **Next focused task, before P4 acceptance (not part of P11):** `payment_status` is not credit-note-aware
  (existing policy), so an order settled at its net invoice after a credit note would show PARTIAL with a ₹0.00
  balance. To be designed, tested and approved separately.
  **2026-09-26: implemented locally as `P12_payment_status`, not deployed** — five settlement statuses
  (UNPAID, PARTIAL, PAID, REFUND_DUE, CREDITED), refreshed by every payment, reversal, credit-note and refund write;
  no production row changes (all 1,034 orders stay UNPAID).

---

## History — the analysis this decision was made on (kept unedited)

Status before the decision: **UNRESOLVED — only real credit-note issuance in production is blocked pending this.** Closure (P4), returns (P5) and re-planning (P6) do not depend on it.
No accounting policy has been chosen or coded, and nothing refunds or adjusts money automatically.

**2026-09-25 re-verification.** Re-run fresh against the current local stack (production-compatible PHP
8.2/MariaDB 11.8.9), including the partially-paid case this document did not previously cover —
`scripts/demo_p4_paid_invoice_scenarios.php` (read-only demonstration, local/isolated data only, real
`DeliveryReturnService`/`DeliveryReconciliationService`/`CreditNoteService`/`PaymentService`, nothing written
to production).

**2026-09-25 clarification round — the exact restriction, precisely stated.** The owner asked whether "no
real credit note in production" is an enforced server-side policy check or merely a side effect of P4 being
absent. Verified directly in code, not assumed:

* `CreditNoteService::issue()` (`src/Domain/CreditNoteService.php`) contains **no check of any kind** on
  payment status, `outstandingAmount`, or `excessPaidAmount` — those fields are computed only in the
  read-only `eligibilityForOrder()` (reporting), never referenced inside `issue()`. Grepped directly: the
  words "payments" / "outstanding" / "excess" appear in this file exactly where `eligibilityForOrder()`
  computes them for display, and nowhere inside `issue()`.
* The **only** quantity ceiling `issue()` enforces is `requestedQty ≤ closedQty` (`CreditNoteService.php`
  line ~438), where `closedQty` comes from `closedQtyByItem()` — a `SUM(qty) FROM partial_delivery_closures
  WHERE reversed_at IS NULL`. `partial_delivery_closures` has exactly one writer in the whole codebase:
  `DeliveryReconciliationService`, reachable only through `POST
  /orders/{id}/delivery-reconciliation/close-remaining` — P4's own route, confirmed absent from production's
  live `routes.php` (0 matches, read-only SSH check).
* **Therefore**: today, `closedQty` is 0 for every item on every order in production (the table has no
  writer route yet), so `issue()`'s own ceiling check refuses any quantity > 0 for every order — that is the
  entire reason no real credit note exists in production today. It is an **incidental, structural
  consequence of a missing route**, not a deliberate payment/excess guard. **The moment P4 activates and a
  real closure exists, `issue()` will issue a credit note against it with zero regard for the retailer's
  payment position** — the ₹800-paid / ₹200-excess case below would be issuable in production exactly as
  freely as the ₹0-paid case, with nothing in the code today to distinguish them or to stop it.

## What the current implementation does (from `test_acceptance_end_to_end.php` S2/S7 and `scripts/demo_p4_paid_invoice_scenarios.php` — local isolated data, real services)

Order: 10 units, invoice **₹1,000** (₹100 each). The driver delivers **6**; **4** are closed as a permanent shortfall; a credit note is issued for those 4 (**₹400**). Net receivable after the credit note is **₹600** in every case below — excess paid begins the instant payments received exceed ₹600, not only when the invoice is fully prepaid.

| | 1. Paid ₹0 | 2. Paid ₹500 | 3. Paid ₹600 | 4. Paid ₹800 | 5. Paid ₹1,000 |
|---|---|---|---|---|---|
| Invoice (immutable) | ₹1,000 | ₹1,000 | ₹1,000 | ₹1,000 | ₹1,000 |
| Active credit notes | ₹400 | ₹400 | ₹400 | ₹400 | ₹400 |
| **Net receivable** | **₹600** | **₹600** | **₹600** | **₹600** | **₹600** |
| Payments received | ₹0 | ₹500 | ₹600 | ₹800 | ₹1,000 |
| **Outstanding** (floored at 0) | **₹600** | **₹100** | **₹0** | **₹0** | **₹0** |
| **Excess paid** (reported) | ₹0 | ₹0 | ₹0 | **₹200** | **₹400** |
| `retailers.outstanding_amount` | ₹600 | ₹600 | ₹600 | ₹600 | ₹600 |
| Payment rows changed / reversed / added | none | none | none | **none** | **none** |

Run 2026-09-25 against the real handlers (`scripts/demo_p4_paid_invoice_scenarios.php`), not derived by hand.
Case 3 (paid exactly ₹600) needs no decision — it behaves like an ordinary fully-settled invoice. **Cases 4
and 5 both raise the open question below — excess paid is not a "fully prepaid only" problem; it starts the
moment payments exceed the ₹600 net receivable.**

Facts verified in code:
* `retailers.outstanding_amount` is increased **only** by the *accepted (delivered) value* when goods are delivered. **Nothing ever decreases it** — not a payment, not a credit note, not a cancellation. So in case A it already equals the net receivable (₹600) *because the 4 closed units were never added*; the credit note needs no ledger correction there. (Separate observation for the owner: because it never decreases on payment, this balance is a running total of delivered value, not "money still owed" — it is also what the credit-limit check at order capture uses. Confirm that is intended.)
* The credit-note screen and Payment/Collection Summary are credit-note-aware and **report** the ₹400 excess; nothing acts on it.
* A payment can only be reversed **whole**, and a reversal marks the payment as never received. It is **not** a partial refund; there is currently no way to record a partial refund of a payment.

## Prior recorded direction (found in the repo — NOT treated as decided)
The 7B migration (`2026_09_10_partial_delivery_foundation.sql`) records "Phase 7B business decision #4": *excess payment after a credit note becomes a customer credit/advance balance — never a negative `retailers.outstanding_amount` and never an automatic refund*; the ledger for it was deliberately not built. **Please confirm whether that still stands.** Until you do, treat the credit-note-on-a-paid-invoice treatment as **unresolved**.

## Options for case C (excess paid)
1. **Refund outside the system** (cash/bank) with a note; the excess stays visible as "excess paid". No code. The **existing payment record stays exactly as it is** — do NOT reverse it to "simulate" a partial refund.
2. **Customer credit / advance balance** (the recorded 7B direction): a separate credit ledger applied to the retailer's next invoice. Needs a new table and rules — not built.
3. **Allocate the excess to another open order** of the same retailer. Needs allocation logic — not built.
4. **Record the refund in the system** as its own refund entry linked to the payment (partial refunds supported). Needs a new payment-side record type — not built; **today's only correction tool is reversing a payment in full**, which states the payment never happened and is *not* an equivalent of refunding ₹400 of ₹1,000.

Also decide: may a credit note be issued when it would create excess paid, or must the payment position be settled first? (Today it is allowed.)

## Recommendation (2026-09-25, not a decision made on your behalf — none of P4/P5/P6 depend on it either way)

**Option 1** — refund outside the system, no code — for these reasons, weighed against the other three:

* It is the **only option that needs zero new code, no new table, and no new payment-record type**, so it
  carries no risk of a new bug in protected financial code while nothing has been decided yet.
* It **already matches what the system does today**: `excessPaidAmount` is already correctly computed and
  already visible on the credit-note/Payment Summary screens (verified above, case C) — choosing option 1
  requires no change at all, only a documented process for the owner/staff to follow when it happens.
* It keeps the existing payment record **completely intact**, consistent with this codebase's own
  established discipline that a payment is only ever reversed whole, never silently adjusted.
* It does **not** foreclose options 2–4 later — none of them are blocked by adopting option 1 now, and each
  would still be a substantial, separately-reviewed change to protected payment/credit-note code whenever
  the owner wants proper in-system ledger accounting instead of an off-system refund process.

**Not recommended for now**: options 2–4, purely because each needs new protected-file code (a new table,
new allocation logic, or a new payment-record type respectively) that has not been reviewed or authorized,
and the 7B "customer credit/advance balance" direction (option 2) is itself explicitly noted above as
**still unconfirmed** by the owner, not yet a decided policy to implement.

**This is a recommendation only.** No code was changed to implement any option; `excessPaidAmount` reporting
is unchanged, no refund/reversal/allocation logic was added anywhere.

### Outcome of that recommendation (2026-09-25)

**The owner did not take option 1.** They chose a **minimal in-system refund register** instead — closest to
option 4, but deliberately narrower: it records *completed external* payouts and derives the remaining
refund due, rather than introducing a general payment-side refund record type tied to a specific payment.
Options 2 and 3 (customer-credit carry-forward, cross-order allocation) remain **not implemented and not
authorized**. See "The decided policy" at the top of this document; implemented as `P11_refund_register`.

The open sub-question above — *"may a credit note be issued when it would create excess paid, or must the
payment position be settled first?"* — is answered by the decided policy: **it is still allowed.** Issuing
simply creates a "Refund due" that must then be paid out and recorded. No new block on issuance was added.

## Status now
The refund register is implemented and fully tested **locally only**. No real credit note or refund exists in
production, and none may be created until the owner deploys `P11_refund_register` (which must precede P4) and
then performs QA on a genuine transaction. The separate retailer-balance finding remains in
`RETAILER_BALANCE_FINDING.md`, unaffected by any of this.
