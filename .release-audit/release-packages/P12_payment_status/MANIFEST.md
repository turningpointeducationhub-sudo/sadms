# P12 — Payment-status consistency (settlement status)

**Status: DEPLOYED to production 2026-09-26** (server UTC: M8 18:50:52Z · PHP 19:00:55–56Z · `index.html`
19:22:36Z), verified — see `DEPLOYMENT_LOG.md` "P12". No business transaction created; P4/P5/P6 remain disabled.

## The problem it fixes

`orders.payment_status` was written only by payment create/reverse and compared cash received with the gross bill.
Credit notes and refunds never touched it, so after a credit note an order settled at its net invoice kept showing
PARTIAL beside ₹0.00 outstanding, and an over-paid order showed PAID while money was owed back.

## Final status rules (plain language)

The status is the order's **financial** state, separate from its order/delivery status. It is worked out from the
same numbers the balance uses (`OrderFinancialPosition`: net invoice = invoice total − credit notes; money
retained = payments − completed refunds). Checked in this order:

| Status (badge) | When |
|---|---|
| **REFUND_DUE** ("REFUND DUE", red) | The retailer is owed money back — always shown, never hidden behind "paid" or "credited". |
| **CREDITED** ("CREDITED") | Credit notes cancelled the whole invoice and no money is held — nothing was or is to be collected. Never shown as paid. |
| **PAID** | Nothing left to collect and money received covers it. |
| **PARTIAL** | Something left to collect and some money is held. |
| **UNPAID** | Something left to collect and no money held (also after a reversal leaves refunds exceeding payments). |

Before an invoice exists the order total is the basis (pre-invoice advances unchanged); after, the issued invoice
total (the rounding basis P11 settled). A zero-value order with nothing paid stays UNPAID (none exist in production).

## How it stays consistent

* One rule: `OrderFinancialPosition::settlementStatus()` — no second money formula.
* One writer: `PaymentService::refreshPaymentState()` rewrites `paid_amount` + `payment_status` from live records,
  called inside the order-locked transaction of **every** money write: payment create, payment reversal, credit-note
  issue (`CreditNoteService::issue()`), refund record and refund correction (`RefundService`).
* Every reader uses the stored value or the same rule: Orders list/detail badge, payments card, Payment Summary
  row badge, **status filter** and **counts** (now five: + `refundDueCount`, `creditedCount`).
* Receipts, `paid_amount`, invoices, credit notes and refunds are never changed; no settlement transaction is invented.

## Dependencies and order

* Requires P11 rev. 3 live (it is). Independent of P4/P5/P6; must precede P4 acceptance (owner request).
* **M8 must be applied before the PHP files** — the new code writes the two new values.
* No `routes.php` change. Frontend is a full build = deployed P11 source + the 5 files below only.

## Baseline (live, read-only 2026-09-26)

| Live file | sha256 (= deployed P11) |
|---|---|
| `src/Domain/OrderFinancialPosition.php` | `309e9c596ff63e9a…` |
| `src/Domain/PaymentService.php` | `25ff5e886328712c…` |
| `src/Domain/RefundService.php` | `a3a817d239326342…` |
| `src/Domain/CreditNoteService.php` | `b3c73fc894fe0fcb…` |
| `src/Http/Controllers/PaymentReportController.php` | `64f5a4f5f91b01b7…` |
| `src/routes.php` / `public_html/index.html` | `4fc7ed63…` / `331d50e3…` |
| untouched: VehiclePlanSummaryController / CompanyController / DocumentSellerSnapshot / DocumentBuilder | `86d40235…` / `425f61d6…` / `58ba3603…` / `d753e90d…` |

## Inventory

| File | sha256 | |
|---|---|---|
| `database/migrations/2026_09_26_orders_payment_status_settlement.sql` (M8) | `6e6954bc86e3ed18…` | appends `REFUND_DUE`, `CREDITED` to the ENUM; no row updated; metadata-only |
| `…settlement.ROLLBACK.sql` | `b9d04a8d9a4b8f65…` | guarded: refuses while any row uses a new value |
| `src/Domain/OrderFinancialPosition.php` | `782db045c3494f7e…` | + `settlementStatus()`, `SETTLEMENT_STATUSES` |
| `src/Domain/PaymentService.php` | `7c1b6efc77f3674d…` | `refreshPaymentState()` replaces the cash-only `statusFor()` |
| `src/Domain/RefundService.php` | `db6d3c8503c72b23…` | refresh after record and after correction |
| `src/Domain/CreditNoteService.php` | `86a2546f1b8abf44…` | refresh inside `issue()` (only reachable once P4 is enabled) |
| `src/Http/Controllers/PaymentReportController.php` | `a159ef43237a0e9c…` | 5-value filter + counts |
| `patches/*.diff_from_deployed_P11` | — | each verified to reproduce `files/` from the deployed P11 copy |
| frontend `lib/paymentStatus.ts` `10b27087…` (new), `PaymentSection.tsx` `638c66c5…`, `OrdersPage.tsx` `451a2f6b…`, `PaymentCollectionSummaryPage.tsx` `a7c5fd95…`, `OrderDetailPage.tsx` `40c30a61…` | | shared badge text/tone; filter options; two tiles shown only when > 0 |
| `frontend_candidate/dist/` | `index.html` `7239f69eb6fd6b3840542bfd49cc39550bba7bf31575aff1c783eacc5605ff3b` | 138 files; 112 to upload / 25 already on origin (fresh read-only listing); no name clashes; built with the live recipe |

## Production data impact (measured read-only, 2026-09-26)

The new rule was evaluated against all 1,034 production orders (temporary CLI copy, SELECT only, removed after):
**all 1,034 remain UNPAID — 0 stored values change.** Production has 0 active payments, 0 refunds, 0 credit notes.
No backfill is needed; M8 updates no row.

## Verification

* Focused: `test_refund_service.php` 53/53 (47 matrix ₹0/500/600/800/1,000 → UNPAID/PARTIAL/PAID/REFUND_DUE/REFUND_DUE;
  48 partial→completed refund; 49 correction both ways; 50 reversal after refund → UNPAID → PARTIAL → PAID; 51 full
  credit no payment → CREDITED, with payment → REFUND_DUE → CREDITED; 52 pre-invoice advances; 53 rounding both
  directions; 54 sweep: stored = rule = card for every order), `test_refund_router.php` 11/11 (R11: order detail,
  Orders list, payments card, Payment Summary row, all five filters and counts agree over real HTTP),
  `test_payment_report.php` 30/30 (84).
* **Full regression — NOT completely passing:** local MySQL and PHP 8.2.33 + MariaDB 11.8.9 both: 69 suites, **68
  pass, 1 fails** (1,369 assertions). The failure is the pre-existing **`test_godown_controller.php` check 35** fixture
  FK, unrelated (fails identically on the P11 baseline). M8 rehearsed from the real file on MariaDB 11.8.9.
* Frontend 71 files / **874 tests**; `tsc` clean; build clean. Browser (built candidate, API mocked locally) **5/5**:
  list, detail and Payment Summary badges/filters/tiles. Screenshots in `screenshots/`.
* Pre-existing, unrelated, unchanged: 390 px Order Detail overflow (measured identical on the live build —
  `evidence/overflow_390px_baseline_from_P11.txt`).

## Deployment (executed as written, 2026-09-26 — see DEPLOYMENT_LOG.md)

1. Verify the baseline table; drift → STOP. Back up the 5 PHP files, `public_html`, and the DB (restore-verified).
2. **M8 first**; confirm the ENUM and that row counts per status are unchanged.
3. PHP files, staged and atomically renamed, dependency order: OrderFinancialPosition → PaymentService →
   RefundService → CreditNoteService → PaymentReportController. Every intermediate state is compatible (new
   methods exist before their callers).
4. Frontend: upload the 112 new assets, verify, `index.html` last.
5. Read-only checks: status counts identical to before (all UNPAID today), pages load, P4–P6 still 404.

## Recovery after deployment (from 2026-09-26T18:50:52Z)

Backup/kit: `~/sadms_release_backups/pre_p12_20260926_182414Z/` (restore-verified DB dump, 5 pre-P12 PHP files +
routes, full pre-P12 `public_html`, `recovery/` with M8, the guarded ROLLBACK and `verify_readonly.php`).
**P11 is never rolled back by a P12 recovery** — the pre-P12 files restored below are P11's own deployed copies.

**Step 0 — read-only compatibility check (all of it, not just the new statuses):**
```sql
SELECT COUNT(*) FROM orders WHERE payment_status IN ('REFUND_DUE','CREDITED');                 -- new values stored
SELECT COUNT(*) FROM payments WHERE created_at >= '2026-09-26 18:50:52' OR reversed_at >= '2026-09-26 18:50:52';
SELECT COUNT(*) FROM refunds  WHERE created_at >= '2026-09-26 18:50:52' OR corrected_at >= '2026-09-26 18:50:52';
SELECT COUNT(*) FROM credit_notes WHERE created_at >= '2026-09-26 18:50:52';
```
plus run `recovery/verify_readonly.php` (stored ≠ rule must be 0).

**A. All four counts 0** → code rollback is compatible: restore the 5 PHP files from `backend/` (reverse dependency
order: PaymentReportController, CreditNoteService, RefundService, PaymentService, OrderFinancialPosition — each
staged + atomic rename), then `index.html` from `frontend_before_p12/` (P12 assets may stay). The guarded ROLLBACK
may then narrow the ENUM — only after the code is back and only if its check returns 0; leaving M8 in place is
also safe (old code never writes the new values).

**B. Any payment/refund/credit-note write since M8, but no new status value stored** → the statuses written were
computed by the P12 rule. Before rolling back, compare each affected order under both rules; if the pre-P12 rule
would store a different value (e.g. after a credit note), rollback would leave that row inconsistent with the old
code's own expectations — prefer fix-forward. Do not run the ENUM rollback until A holds.

**C. Any REFUND_DUE/CREDITED stored** → no ENUM rollback, no pre-P12 code/frontend restore (old code and frontend
would mislabel those orders). Preserve the data and fix forward.

**Never** restore the database dump over later work. SADMS has no maintenance mode.

## Owner read-only QA checklist (no transactions)

1. **Orders** list: loads; Payment status column shows UNPAID for existing orders (all are unpaid today).
2. An order's detail: Payment summary card shows Status **UNPAID**, balances as before.
3. **Payment/Collection Summary**: loads; totals unchanged (outstanding ≈ ₹21,97,350 over the default scope);
   "Payment status" filter now lists **Unpaid, Partial, Paid, Refund due, Fully credited**; choosing Refund due or
   Fully credited returns no orders today; no Refund Due / Fully Credited tiles appear (they show only when > 0).
4. Retailer list/dashboard credit figures unchanged; vehicle-plan export and an old invoice PDF download unchanged.
5. Credit note card on an order: still "No refunds recorded yet", no Record button (nothing is due).
6. Do not save any payment, credit note or refund for this QA.

