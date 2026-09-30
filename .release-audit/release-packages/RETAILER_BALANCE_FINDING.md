# Finding: `retailers.outstanding_amount` (retailer balance)

Status: **fixed locally, owner-authorized, applied to the working tree** (`Domain/RetailerExposure.php`, shipped in P3+P8).
**No production balance was read or modified.** The section below ("Smallest proposed correction") is the ORIGINAL,
narrower proposal and is kept for the historical record; it was superseded the same day by a corrected, per-order
calculation after a further-authorized review found a cross-order allocation bug in it — see
`EVIDENCE.md` and `test_retailer_exposure.php` (checks 11–14) for the counterexample and the fix. The display surfaces
(`RetailerDashboard`, `NewOrderPage`) — listed as an open decision below when this was only a proposal — are now also
fixed, in package **P8**.

## Classification

Of the three possibilities: **a confirmed defect**, or **a cumulative metric incorrectly used as outstanding debt**, or **an
explicitly documented business rule** —

**It is the first two together, and it is not the third.** The column itself is legitimate and correctly computed: it is a
cumulative, lifetime running total of *delivered value* (Phase 7A/7C intent, confirmed by every writer below). The defect is
that the ONE place that gates a business decision — the credit-limit check — and the TWO places that display a number to a
human both read that cumulative total **as if it were live outstanding debt** ("what does this retailer currently owe"),
which it structurally cannot be, because nothing ever subtracts from it. No migration, comment, or test states it is meant
to be read that way; the refusal message itself ("**Collect payment** or raise the limit first") describes behaviour the
column cannot produce, which is affirmative evidence against "documented business rule" — a documented rule wouldn't tell
the user to do a thing that has no effect.

## Every writer and reader (fresh grep of the current tree, 2026-09-22 — line numbers current as of the cancellation-guard change)

| | Where | What |
|---|---|---|
| **WRITER** | `OrderService::addOutstanding()` — `apps/api-php/src/Domain/OrderService.php:689` (called from `transition()` at **DELIVERED**, whole-order legacy path) | `+ order total`, skipped when the quantity-aware path already credited it |
| **WRITER** | `OrderService::creditDeliveredQuantities()` — `OrderService.php:740` (called by `DriverPortalService` per delivery attempt, Phase 7C quantity-aware path) | `+ accepted (delivered) value only`, telescoping so the sum equals the line total exactly once even across multiple partial deliveries |
| Writers that *decrease* it | **none** — checked fresh: not `PaymentService::create()`/`reverse()`, not `CreditNoteService::issue()`, not `DeliveryReconciliationService::closeRemaining()` (7E4), not `DeliveryReturnService::receiveReturn()` (7F2), not order cancellation, not the new cancellation guard added this session | confirmed again with the Part 2 synthetic demo below (closure + credit note both leave it untouched) |
| **READER (decision)** | `OrderService::create()` — `OrderService.php:178-186` — credit-limit check: `outstanding_amount + new order total > credit_limit` → refuse with *"…Collect payment or raise the limit first."* | the only place this column gates behaviour |
| **READER (display, retailer-facing, unconditional)** | `RetailerDashboard.tsx:157-166` — "Credit available" card, `value = credit.available`, `progress = 100 - credit.usedPercent`, danger tone at ≥80% used. Rendered for every retailer regardless of whether a limit is set (hint text says "No credit limit set" only when `limit === 0`; the number/progress bar render anyway) | fed by `DashboardController.php:199-217`: `outstanding = (float) $shop['outstanding_amount']`; `available = max(0, $limit - $outstanding)`; `usedPercent = $limit>0 ? round($outstanding/$limit*100,1) : 0` — same raw column, replicated formula |
| **READER (display, staff-facing, conditional)** | `NewOrderPage.tsx:448-456` — `creditRemaining = creditLimit - outstanding` computed **client-side**, independently of the backend gate, to show "Credit remaining: ₹X" and pre-warn *"This order exceeds the credit limit and will be rejected"* before Save is even clicked. Only rendered when `creditLimit > 0` (line 913) | same raw `outstandingAmount` field the list/detail APIs already return (`RetailerController.php:200`, `Presenter.php:37`) |
| READER (list/sort) | `RetailerController.php:21,200` — `outstanding_amount` is a sortable list column | shown to staff |
| READER (own, independent math — NOT this column) | `CreditNoteService` / `PaymentReportController` compute `financialPosition.outstandingAmount` **per order**, from that order's own invoice/credit-notes/payments — a same-named but entirely different, correctly-computed figure. `CreditNoteSection.tsx:188` displays it. **Do not confuse the two "outstanding" concepts** — this one is correct and out of scope. | confirmed unaffected |
| Earlier Node implementation (historical, not running) | `order.service.ts` read it for the same credit check; `dashboard.routes.ts` computed `available = max(0, limit − outstanding)`; **no writer of any kind existed** (payments were "modelled, no receipt capture") | same intent: it was always meant to represent exposure, never merely "lifetime delivered value" for its own sake |

## Isolated demonstration — real services, production's real schema (structure only, M1–M5 applied), synthetic data

`apps/api-php/scripts/demo_retailer_balance.php`, run 2026-09-22 on PHP 8.2.33 + MariaDB 11.8.9 (production's stack). Full
output: `rehearsal/balance_demo_2026-09-22.txt`. Columns: **stored** = `retailers.outstanding_amount`; **payments** = active
(unreversed) payment total; **exposure\*** = the proposed `max(stored − payments, 0)`; **dash.avail** = `RetailerDashboard`'s
own "Credit available" figure, computed with `DashboardController.php`'s exact formula; **web.remain** = `NewOrderPage`'s own
client-side "Credit remaining" figure, computed with its exact formula. The last two are **what a human actually sees**, not
a description of the code.

### Part 1 — payment, credit-limit gate, reversal (retailer SYN-R1, limit ₹1,000)

| Step | stored | payments | exposure* | dash.avail | web.remain |
|---|---|---|---|---|---|
| 0. new retailer | 0.00 | 0.00 | 0.00 | 1,000.00 | 1,000.00 |
| 1. order A created (6×100=600) | 0.00 | 0.00 | 0.00 | 1,000.00 | 1,000.00 |
| 2. order A **DELIVERED** | **600.00** | 0.00 | 600.00 | 400.00 | 400.00 |
| 3. retailer **pays ₹600 in full** (order PAID) | 600.00 (unchanged) | 600.00 | **0.00** | 400.00 (unchanged) | 400.00 (unchanged) |
| 4. new ₹500 order attempted | — | — | — | — | — REFUSED: *"…takes Synthetic Retailer to 1100.00 against a credit limit of 1000.00. Collect payment or raise the limit first."* |
| 5. the ₹600 payment is **reversed** | 600.00 | 0.00 | 600.00 | 400.00 | 400.00 |
| 6. new ₹500 order attempted again | — | — | — | — | REFUSED (correctly this time, but for the same wrong reason as step 4 — the code cannot tell the two cases apart) |

A fully-paid retailer is refused a new order identically to one who reversed their payment — the two are indistinguishable to
the gate, the dashboard, and the New Order screen, because all three read the same never-decreasing column.

### Part 2 — closure and credit note (retailer SYN-R2, limit 0 = unlimited, matching 972/972 retailers in production today)

| Step | stored | note |
|---|---|---|
| 7. new retailer | 0.00 | |
| 8. order B created (10×100=1,000) | 0.00 | created orders never move the balance |
| 9. plan dispatched | 0.00 | stock left the warehouse; balance still untouched (delivery is what credits it, not dispatch) |
| 10. driver delivers **6 of 10** | **600.00** | only the accepted value — the quantity-aware writer, `creditDeliveredQuantities()` |
| 11. admin **closes** the remaining 4 as an undeliverable shortfall (7E4) | 600.00 (unchanged) | `closeRemaining()` never touches this column |
| 12. admin **issues a credit note** for the closed 4 (₹400) | 600.00 (unchanged) | `CreditNoteService::issue()` never touches this column either |
| 13. retailer pays the correct remaining ₹600 | 600.00 (unchanged) | stored value still shows the FULL 600 — confirms it is a lifetime delivered-value counter, not a live debt figure, even across the closure/credit-note path |

This directly answers the part of the earlier investigation that was previously unresolved: **closure and credit-note
issuance neither move the stored balance nor need to** — the balance was only ever the accepted delivered value (600, not
1,000), so there is nothing to correct for the shortfall. The credit-note-on-a-paid-invoice question remains separately
unresolved (see `BUSINESS_DECISION_credit_note_and_payment.md`) and is untouched here.

## Production evidence (read-only, aggregates only, from the 2026-09-21 assessment — unchanged this pass)
* 972 retailers; **0 have a credit limit set** (all 0 = unlimited) → the gate has never actually refused anyone yet.
  Payments: 3 rows, **0 active** (all reversed). **Latent**: it activates the day a credit limit is set *and* collections
  exist together.
* 19 retailers carry a balance (₹96,332 total). 12 of 19 equal delivered order value exactly (the counter works as
  designed). **7 (₹67,285) are not explained by any order on file** — six have no orders at all; `opening_balance` is 0 for
  every retailer. Origin cannot be determined from the system. **Left untouched**; `proposed/retailer_balance_reconciliation.READONLY.sql`
  lists them for the owner to review.

## Original proposal (superseded same day — kept for the record; see "Applied and corrected" below)

The ORIGINAL proposal was read-side only: new `App\Domain\RetailerExposure::forRetailer()` computing
`GREATEST(outstanding_amount − Σ active payments, 0)` ONCE at the retailer level, and one line at
`OrderService.php:180` to use it instead of the raw column. Archived at
`applied/retailer_exposure.APPLIED_AND_CORRECTED_2026-09-22.diff` — **do not apply it**; it is superseded.

**Bug found in this original formula, with the real handlers, before acceptance:** `PaymentService::create()`
allows a payment up to an order's full total from APPROVED onward — well before its delivered outcome is
known. An order paid in full in advance, whose delivered value later comes up short, has a real "excess" at
the ORDER level. The retailer-level formula let that excess silently offset a DIFFERENT order's real, unpaid
debt: order A paid ₹1,000, delivered only ₹600 (closed+credit-noted for ₹400); order B delivered ₹400, unpaid
— the retailer-level formula gave exposure = 0 (1000 outstanding − 1000 paid), hiding order B's real ₹400 debt
entirely. Reproduced both through the closure/credit-note workflow and with a plain advance payment alone (no
closure, no credit note) — `test_retailer_exposure.php` checks 11–13.

## Applied and corrected (2026-09-22) — the ACTUAL shipped calculation

    exposure(retailer) = Σ over each order: GREATEST(creditedValue(order) − orders.paid_amount(order), 0)

Each order's own term is floored to zero BEFORE summing — never a single retailer-level subtraction — so one
order's excess can never reduce a different order's debt, at any point in the paying order's lifecycle,
closure or credit note or not. `creditedValue(order)` is derived fresh from the same delivered-value/rounding
formula `creditDeliveredQuantities()` itself already uses (proven to telescope exactly, zero drift) rather than
trusting a second, separately-maintained figure. Full account, and the counterexample re-proven against the
actual credit-limit gate (not just the helper): `RetailerExposure.php`'s own docblock, `EVIDENCE.md`,
`.release-audit/release-packages/gen_manifests.py`'s P3 section (`test_retailer_exposure.php`, 17/17).

* No stored balance changes anywhere → no backfill, nothing to migrate, no payment record altered.
* Does **not** redefine the accounting model: `outstanding_amount` keeps meaning exactly what it means today
  ("delivered value to date"); exposure is derived, never stored. An over-payment on any one order floors at 0
  for that order (an advance is not negative debt — it stays visible in `payments`, consistent with the
  recorded 7B direction on customer credit, itself still unresolved) and is never reallocated to another order.
* **The display surfaces are now ALSO fixed** (package **P8**): `RetailerDashboard.tsx`'s "Credit available"
  card and `NewOrderPage.tsx`'s "Credit remaining" warning both read the same corrected figure, with an
  explicit unavailable state (never a stale or invented number) on a backend from before this fix.
* **Alternative considered and not taken:** make `PaymentService::create()`/`reverse()` adjust a stored counter
  directly. Writes in protected payment code; needs an explicit over-payment policy and a symmetrical reversal
  rule; risks drift from the sum of real events over time. The read-side approach avoids all of this by
  computing fresh every time.

## Decisions still needed from you
1. **The 7 unexplained balances — reconciled 2026-09-22, per-retailer, in `SEVEN_BALANCE_RECONCILIATION.md`.**
   None were creatable by any application code path (confirmed against production's own live source); all 7
   need your confirmation of origin/legitimacy before anything is recorded. **Does not block P3/P8** —
   `RetailerExposure` never reads `outstanding_amount`, so this is a standalone data question. Nothing was
   corrected, written off, or added to any exposure figure.
2. Confirm whether "outstanding" as labelled on screens should be relabelled ("delivered value to date") instead of, or
   alongside, showing the now-corrected exposure figure.

## Known unresolved, deliberately not touched here
* Credit note issued against an already-paid invoice — `BUSINESS_DECISION_credit_note_and_payment.md`, still open.
* The event-ordering flake in `test_delivery6c.php` (check 6, ~1/7 runs) — unrelated to this finding, still unresolved,
  listed for awareness only.
