# P11 — Refund register + collectible-amount rule

**Status: DEPLOYED to production 2026-09-26** (M7 15:19:25Z · backend 15:21:25–26Z · `index.html` 16:04:33Z),
verified; see `DEPLOYMENT_LOG.md` "P11 — REFUND REGISTER". No refund, payment or credit note was created.
P4/P5/P6 remain unapproved and absent. Revision 3 content below is exactly what was deployed.

**What P11 does.** (1) Records refunds **already paid out externally** (cash / bank transfer) and derives the
remaining refund due — no gateway, no transfer, no carry-forward, no cross-order allocation, receipts never
reversed (owner policy 2026-09-25, `BUSINESS_DECISION_credit_note_and_payment.md`). (2) Makes every payment-side
figure and the payment limit use ONE collectible-amount rule (owner-authorized 2026-09-26).

## Dependencies and order

* P2, P3, P8, P9, P10 live (all are). **`… → P10 → P11 → P4 → P5 → P6`.** P4–P6 package contents are unchanged.
* **M7 must be applied before any P11 PHP file**: `OrderController`, `PaymentService`, `RetailerExposure`,
  `PaymentReportController` read `refunds` on the Orders list, order payments card, retailer list/dashboard,
  order-creation credit check and Payment Summary.
* **routes.php patch chain (re-executed 2026-09-26 on a fresh read-only copy of live `e6718b3e…`):** P11 alone →
  `4fc7ed63eb9a2228cf3de699ec1d00febbd5315785a8c728a50ee0da577c5f68`; then the UNCHANGED P4 → P5 → P6 patches apply
  cleanly → `c5aaa4d0d6cfdbadacd3f54139685f5b6662ca568d3733b7c1f3369a893efffb` = local `src/routes.php`
  byte-for-byte. (The chain's end hash changed from the older `11cab123…` only because P11's own route comment
  was corrected; P4–P6 lines are identical.)

## Production baseline — verified read-only 2026-09-26 (nothing written)

| Live file | sha256 | P11 action |
|---|---|---|
| `src/routes.php` | `e6718b3e72a066c7…` | patch |
| `src/Domain/CreditNoteService.php` | `e22183866ea00e11…` (P9) | replace (`diff_from_live_P9`) |
| `src/Support/Capabilities.php` | `e854d62602140936…` (P3) | replace (`diff_from_live_P3`) |
| `src/Domain/RetailerExposure.php` | `8e301b1c8c730bb0…` (P3) | replace (`diff_from_live_P3`) |
| `src/Domain/PaymentService.php` | `c0c4b2f028bb66f6…` | replace (`diff_from_live`) |
| `src/Http/Controllers/PaymentReportController.php` | `7a1ae54c3da2e24c…` | replace (`diff_from_live`) |
| `src/Http/Controllers/OrderController.php` | `7c9ad28e1574d566…` | replace (`diff_from_live`) — **new in rev. 3** |
| `VehiclePlanSummaryController.php` | **`86d40235d51b…`** (export fix) | untouched |
| `CompanyController.php` (settings guard) | `425f61d6c51baba2…` | untouched |
| `DocumentSellerSnapshot.php` / `DocumentBuilder.php` (document snapshots) | `58ba3603…` / `d753e90d…` | untouched |
| `public_html/index.html` | `43ab2af22f53…` | replaced by this package's full build |
| DB | no `refunds` table; 0 credit notes; 0 active payments (4 payment rows, all reversed); 875 invoices, all with a positive persisted total | M7 creates `refunds` |

Every patch in `patches/` was applied to the exact live copy and reproduces `files/` byte-for-byte. Any drift at
deployment time → **STOP**.

## Inventory

| File | sha256 | |
|---|---|---|
| `database/migrations/2026_09_25_refunds.sql` (M7) | `8207f63b796b0618…` | NEW table only. `reference` NOT NULL; `request_fingerprint`; stored `active_reference` + `UNIQUE (tenant_id, method, active_reference)` |
| `src/Domain/OrderFinancialPosition.php` | `309e9c596ff63e9a…` | NEW — the single money rule (single-order + batched) |
| `src/Domain/RefundService.php` | `a3a817d239326342…` | NEW |
| `src/Http/Controllers/RefundController.php` | `29234cbf01fdd1d3…` | NEW |
| `src/Domain/CreditNoteService.php` | `b3c73fc894fe0fcb…` | refund-aware position, `refunds[]`, `capabilities`; `issue()` untouched |
| `src/Support/Capabilities.php` | `271491856253520c…` | `RECORD_REFUND` |
| `src/Domain/PaymentService.php` | `25ff5e886328712c…` | **payment limit** + summary + status basis |
| `src/Domain/RetailerExposure.php` | `d67830f3bc6e0d8c…` | refund-aware; delivered value capped at net invoice |
| `src/Http/Controllers/PaymentReportController.php` | `64f5a4f5f91b01b7…` | invoice basis + refunds |
| `src/Http/Controllers/OrderController.php` | `b081a5cae187f395…` | Orders list/detail `balance` = collectible (batched, no N+1) |
| `src/routes.php` | patch only | `patches/routes.php.diff` — never a full-file copy |
| `patches/routes.php.KILL_SWITCH_disable_refund_mutations.diff` | — | recovery: comments out the 2 refund routes + capability (applies to P11 alone and after P4–P6; reverses cleanly; `php -l` clean) |
| frontend `types/refund.ts` `b8d7f7ad…`, `types/creditNote.ts` `3054dc6c…`, `RecordRefundDialog.tsx` `8cffbac2…`, `CorrectRefundDialog.tsx` `41563461…`, `CreditNoteSection.tsx` `8d23ec75…`, `PaymentSection.tsx` `3b6cafe5…` | | the only six files differing from the live build's archived source |
| `frontend_candidate/dist/` | `index.html` `331d50e383fb42dc5e25ddc875f34a309240b021398bfefd67c24fc6d52865d4` | 136 files; `DIST_MANIFEST.sha256`; 110 to upload / 25 already on origin (vs read-only live listing); every referenced asset present. Built with the live recipe (`VITE_API_URL=https://sadms.shop/api/v1 npm run build`, Node v26.3.1, identical lockfile and config) |

## The single money rule (`OrderFinancialPosition`)

```
basis        = issued invoice total (invoices.total_amount) once invoiced;
               orders.total_amount before invoicing (the established advance rule)
net invoice  = basis − ISSUED credit notes
retained     = active payments − completed (non-corrected) refunds
outstanding  = max(net invoice − retained, 0)      ← the collectible amount
refund due   = max(retained − net invoice, 0)
```

Used by: payment write limit; payment card (`balance` = `outstanding`, so even the older live frontend agrees
with the server during the deployment window); Orders list/detail `balance`; Payment Summary balance/sort/
total (plus `refundDue`, `totalRefundDue`, `billingTotal`); credit-note card; refund write validation; retailer
exposure (`max(min(delivered value, net invoice) − retained, 0)` per order). `payment_status` compares money
received with the **basis** (not credit-note-aware — unchanged `PAYMENT_STATUS_COUNT_POLICY`). `totalSales`
stays the gross order total. Exact decimal throughout; no new rounding; no historical row rewritten.

## Corrections in revision 3

1. **Payout reference required** for CASH (voucher number) and BANK_TRANSFER (transaction reference), server
   (Validator + service) and screen; never generated. Normalized (trim, collapse whitespace, upper-case). One
   counted record per payout per tenant — service check with a clear message, backed by the DB unique key for
   the concurrent cross-order case. Separate partial payouts use their own references. A correction voids the
   old row first, so its replacement keeps the genuine reference and only one refund counts; the correction
   dialog pre-fills the original reference, method and date.
2. **Idempotency:** exact retry (same key, same normalized payload, same order) returns the existing row; the
   same key with a changed payload or on another order → 409. An exact retry of a correction returns the
   existing result; a different correction → 409.
3. **Server-side payment limit** (owner-authorized): `PaymentService::create()` refuses any amount above the
   collectible amount, computed after the order lock from live payments/refunds/credit notes. Before invoicing
   the rule is exactly the old one (up to the order total — advances are not limited by delivered value).
4. **Rounding basis settled** — invoice total once invoiced (below).
5. **Recovery** — kill switch + capability gating instead of refund-unaware rollback (below).

## Settled rounding behaviour and its measured effect

Production has 875 invoices, all with a positive persisted total; no dispatched/delivered order lacks one, so
the invoice basis is never ambiguous. 35 invoices differ from their order total (2026-09-05 round-off reversal):

| Orders | Status | order − invoice | Effect of P11 |
|---|---|---|---|
| 29 | OUT_FOR_DELIVERY, unpaid | +₹0.20 … +₹0.40 (Σ ₹9.40) | collectible amount and card/list/report balance show the invoice figure — ₹0.20–0.40 lower each; the difference is **not collectible** and never becomes a phantom refund due |
| 3 | OUT_FOR_DELIVERY, unpaid | −₹0.40 … −₹0.50 (Σ −₹1.30) | ₹0.40–0.50 higher each — the full invoiced amount is collectible |
| 3 | CANCELLED | +₹0.20 … +₹0.40 (Σ ₹0.80) | display only (no payments on cancelled orders) |

Total open outstanding across all fulfilled-scope orders: ₹21,97,358.19 → ₹21,97,350.09 (−₹8.10). No order
total, invoice or payment is rewritten; the difference is shown, not discarded (the card shows "Invoice amount
(billed)" next to the order total when they differ). All other orders: identical figures (invoice = order).

## Tests (2026-09-26)

* `test_refund_service.php` **45/45**, `test_refund_router.php` **10/10** (real HTTP, incl. R6/R7 refund races,
  **R9 two simultaneous payments cannot exceed the collectible amount**, **R10 the same payout posted to two
  orders at once is counted once**), `test_retailer_exposure.php` 22, `test_payment_report.php` 29,
  `test_payment_service.php` 40, `test_delivery6e3b.php` 14 (harness now loads the shared class).
* Owner cases: net 600 / paid 500 → ₹100 accepted, ₹100.01 refused (37); paid 800 → refused (38); paid 800 +
  refunded 200 → outstanding 0, refused (38); reversal creating ₹800 debt → exactly ₹800 collectible (39);
  advance before invoice up to order total (40); rounding both directions (41, 42, report 83, exposure 18/19);
  batch = single rule (45); DB constraint proof (44); kill switch (46).
* **Full backend regression — NOT completely passing:** local MySQL and PHP 8.2.33 + MariaDB 11.8.9 both: 69
  standalone suites, **68 pass, 1 fails**, 1,360 assertions. The failure is **`test_godown_controller.php` check 35**
  (fixture FK on `vehicle_plans.godown_id`), pre-existing: it fails identically with every P11 file reverted to
  the live baseline (verified 2026-09-26). Logs in `evidence/`.
* Frontend: 71 files / **868 tests pass**; `tsc` clean; build clean.
* Browser (real Chromium, built candidate, all API calls answered locally): **18/19** — the 1 is the
  **pre-existing 390 px overflow** (Order lines table; 624 px on the live build and on this candidate —
  `evidence/overflow_390px_live_vs_candidate.txt`). Screenshots 1–8 in `screenshots/`.

## Deployment (only after explicit owner approval)

1. Verify the baseline table. Drift → STOP.
2. Back up (timestamped, mode 600, checksum-verified) the 7 PHP files above and all of `public_html`.
3. **M7 first.** Confirm `refunds` exists, is empty, and has `uq_refunds_active_payout`.
4. New PHP files → replaced PHP files → `routes.php` patch last. `php -l`; classes load via `src/autoload.php`.
5. Frontend: upload `UPLOAD_LIST_new_assets.txt`, verify 200 each, then `index.html` last; curl every
   referenced asset.
6. Read-only checks: refund routes 401 unauthenticated / 403 wrong role; Orders list, a payments card,
   retailer list/dashboard, New Order, Payment Summary load; one of the 29 round-off orders shows its invoice
   figure as balance. **No test refund and no test payment on production.**

## Recovery after deployment (production state from 2026-09-26T16:04:33Z)

Backup and kit: `~/sadms_release_backups/pre_p11_20260926_151128Z/` — DB dump (restore-verified), the 7
pre-P11 backend files, full pre-P11 `public_html`, and `recovery/` (kill switch diff, P11 routes diff, read-only
verification scripts).

**Step 0 — always first, read-only: what has happened under P11?**
```sql
SELECT COUNT(*) FROM refunds;                                   -- any refund, active or corrected
SELECT COUNT(*) FROM payments WHERE created_at >= '2026-09-26 15:21:25' OR reversed_at >= '2026-09-26 15:21:25';
SELECT COUNT(*) FROM credit_notes WHERE created_at >= '2026-09-26 15:21:25';
SELECT MAX(created_at) FROM audit_logs;                          -- other activity since the backup
```

**A. Nothing financial has happened under P11 (all three counts 0).** Full code rollback is compatible: restore
the 7 backend files from `backend/` (routes.php first, so the refund routes vanish before their classes), then
restore `public_html/index.html` from `frontend_before_p11/` (P11 assets may stay; nothing references them). The 3
new PHP files may stay (unreferenced). M7 may stay (old code ignores it); drop it only if still empty and only
after the code is back. **Never restore the database dump** if anything at all was written after
2026-09-26T15:11:28Z — it would erase legitimate orders, deliveries and other work.

**B. Payments or reversals have happened under P11, but no refund and no credit note.** Do not roll back blindly.
Those payments were accepted against the invoice-based limit; pre-P11 code limits and statuses against the order
total. Check each such payment's order: if it is one of the 32 round-off orders (invoice ≠ order total) the
pre-P11 code would show a sub-rupee balance/status inconsistency for it — review first, prefer fix-forward.
Otherwise the rollback in A is compatible.

**C. Any refund row or post-P11 credit note exists.** Refund-unaware code must NOT be restored (it would show
refunded money as still due, understate debt, and let the payment limit and credit-limit check ignore refunds).
1. **Kill switch** to stop refund entries: back up `src/routes.php`, apply
   `recovery/routes.php.KILL_SWITCH_disable_refund_mutations.diff`, `php -l`, verify the two refund routes 404.
   Refund table, audit history, refund-aware balances, payment limit and credit-limit check all stay; the screen
   hides the refund actions (capability off). Reverse the diff to re-enable.
2. **Fix forward**: a compatible, refund-aware corrected file, tested on the PHP 8.2 + MariaDB 11.8 rig, deployed
   with the same staged/atomic method. SADMS has no maintenance mode; a total write stop needs a separately
   approved web-server-level block.
3. Never drop `refunds`, never edit/delete refund rows or their `audit_logs`, never restore pre-P11 financial
   code or the pre-P11 frontend, never restore the DB dump.

## Owner read-only QA checklist (no transactions)

1. Open **Orders**: page loads; balances look as before (except the 32 round-off orders — see 3).
2. Open any delivered order: **Payment summary** card shows Final order amount, Received, Balance, Status — no
   "Refund due" line; **Credit note** card shows Completed refunds ₹0.00, Refund due ₹0.00, "No refunds recorded
   yet", and **no** "Record completed refund" button.
3. Open one of the round-off orders (e.g. an OUT_FOR_DELIVERY order whose invoice total ≠ order total): the card
   shows **Invoice amount (billed)** next to the order total, and Balance equals the invoice amount.
4. **Payment/Collection Summary**: loads; totals plausible (total outstanding ≈ ₹21,97,350 for the full fulfilled
   scope if no filter).
5. **Retailers** list and a retailer's dashboard: "Credit available"/exposure unchanged from before.
6. **Vehicle plan export** and a **historical invoice PDF** re-download: unchanged.
7. Company settings screen: still protected as before.
8. Do **not** click Add payment / Save, Issue credit note, or anything that records data for this QA.

## Known limitations

* SADMS controls records only. It cannot stop cash or a transfer being paid twice outside the system; the
  reference rule stops the **same** payout being recorded twice, not a second real payout under a new voucher.
* One real transfer covering refunds on two orders can be recorded against one order only (a reference counts
  once per tenant); such payouts must be made separately per order — consistent with "no cross-order allocation".
* `payment_status` stays cash-vs-invoice and not credit-note-aware (existing policy): after P4, an order settled
  at its net invoice following a credit note shows PARTIAL while its balance is ₹0.00. Owner decision before P4
  real-transaction QA; not a P11 blocker.
* The 4 historical payment rows (all reversed) and 1 historical CASH payment without reference are untouched.
