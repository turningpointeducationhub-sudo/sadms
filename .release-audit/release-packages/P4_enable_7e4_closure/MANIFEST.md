# P4 — Enable remaining-quantity closure (7E4)

## ▶ CURRENT — DEPLOYED 2026-09-26T19:59:20Z (server UTC); live routes.php = 681855687fb590f970d2be5129597f3787aee4d8c647398891d312caaf476c37 — see DEPLOYMENT_LOG.md "P4". Backup: `~/sadms_release_backups/pre_p4_20260926_195919Z/`

Everything below this section is history; where it conflicts, **this section wins**.

**What deploying P4 changes:** one line pair in `src/routes.php` — `POST /orders/{id}/delivery-reconciliation/close-remaining`
(SUPER_ADMIN only) and `Capabilities::enable(CLOSE_REMAINING)` — plus a comment edit. **Nothing else:** no PHP file, no
migration, no frontend build. All closure code is already live (P3) and byte-identical to the tested tree.

### Baseline verified read-only (2026-09-26/27)
* Whole `src` tree: 79 PHP files, **identical to the tested local tree except `routes.php`** (local carries P4–P6).
  Includes DeliveryReconciliationService `304dad07…`, DeliveryReconciliationController `c7e78945…`, CreditNoteService
  `86a2546f…` (P12), PaymentService `7c1b6efc…` (P12), OrderFinancialPosition `782db045…` (P12), RefundService
  `db6d3c85…` (P12), OrderService `7415f493…` (cancellation guard), VehiclePlanService `41f68a53…`, export fix
  `86d40235…`, CompanyController `425f61d6…`, DocumentSellerSnapshot/DocumentBuilder `58ba3603…`/`d753e90d…`.
* Live `routes.php` **`4fc7ed63eb9a2228…`** (P11); `index.html` `7239f69e…` (P12).
* Schema already present: `partial_delivery_closures` with `uq_pdc_idempotency (tenant_id, idempotency_key,
  order_item_id)` (migrations 2026_09_12 and 2026_09_17 in the ledger); 0 closures. **No migration needed.**
* Live frontend already contains the control, gated on `capabilities.closeRemaining` AND data; the served bundle
  `OrderDetailPage-DL5yYu5x.js` is byte-identical to the candidate. **No frontend deploy needed.**

### The patch (use ONLY this)
* `patches/routes.php.diff` — sha256 `f63e1f2187e245f5e68d4cf889a4f031a460192294a1003e68fd41bed75f8f20` (content
  reviewed 2026-09-27; it had no earlier recorded checksum). Applied to a fresh read-only copy of live `4fc7ed63…`:
  clean, `php -l` clean → **expected result `681855687fb590f970d2be5129597f3787aee4d8c647398891d312caaf476c37`**.
  Result keeps both P11 refund routes + `RECORD_REFUND`; P5/P6 lines: 0.
* The old full-file snapshot was moved to `STALE_DO_NOT_DEPLOY/` — it predates P10/P11 and would delete their routes.
* `patches/routes.php.P4_DISABLE_future_closures.diff` — sha256 `2f7fe47360d43b423395adad27e6409e2fe35fd6bb05a1544ffacdf16fa9c132`:
  comments out exactly the P4 route + capability. Applies to the post-P4 file (→ `1a326b13518579b2…`) **and** still
  applies after P5/P6; reverses cleanly; keeps P11 lines.

### Dependencies
* P11 and P12 live (they are). **P5 and P6 are NOT prerequisites:** closure only *reads*
  `delivery_rejection_returns` (schema live, 0 rows), requires the source plan COMPLETED or no active membership (no
  release needed), and the UI shows only the close action when only `closeRemaining` is on (verified in Chromium).
* Consequence to understand before approving: **credit-note issue is already live** (`POST /orders/{id}/credit-notes`,
  7G2). The first real closure makes that order's closed quantity creditable immediately — issuing is still a
  separate, explicit SUPER_ADMIN action.

### Focused verification (synthetic local data; capabilities exactly as after P4: RECORD_REFUND + CLOSE_REMAINING)
Local MySQL and PHP 8.2.33 + MariaDB 11.8.9: **17 focused suites, 393 assertions, 0 failures** on both (`evidence/`).
New `tests/test_p4_integration.php` 12/12:
1 capabilities: close on, return/re-plan off, closure works without P5/P6 · 2 closure changes nothing but closure
records + audit (delivered qty, status OUT_FOR_DELIVERY, stock, stock movements, payments, refunds, credit notes,
invoice, invoice snapshot, retailer ledger, P12 status all identical) · 3 same-key replay = 1 row; second/over-closing
refused · 4 no automatic credit note; issuing one → net ₹600, UNPAID · 5 paid ₹600 → PARTIAL → closure+CN → PAID ·
6 paid ₹800 → REFUND_DUE ₹200 until a real payout is recorded (no automatic refund; further payment refused) → PAID ·
7 invoice snapshot byte-identical, credit note gets its own snapshot · 8 retailer exposure unchanged by closure and
credit note · 9 fully closed quantity cannot be released for re-planning · 10 cancel after closure refused, stock
unchanged · 11 other tenant 404 · 12 real HTTP: no role / DRIVER / SALES_EXECUTIVE → 403, other tenant → 404.
Concurrency: `test_delivery_reconciliation_close_remaining.php` 55/56 (real HTTP double-close / same-key race).
Frontend: gate tests 96/96; Chromium on the live build: today no button; P4-only → button, no return/re-plan
actions; dialog sends nothing until confirmed (`screenshots/`).
**Full-suite status unchanged:** pre-existing `test_godown_controller.php` check 35 fixture failure and the 390 px
Order Detail overflow remain disclosed, unrelated, unresolved.

### Deployment procedure (only after explicit approval)
1. Read-only preflight: live `routes.php` = `4fc7ed63…`; `index.html` = `7239f69e…`; the 79-file `src` manifest
   matches; `partial_delivery_closures` has 0 rows. Any drift → STOP.
2. Backup (mode 700/600): `routes.php` → `~/sadms_release_backups/pre_p4_<ts>/`, checksum-verified. (DB dump
   optional — P4 writes no data at deployment — but take one for the record.)
3. Stage `routes.php.p4new` = live file + `patches/routes.php.diff`; verify **`68185568…`**; `php -l`; atomic `mv`.
4. Read-only verification: unauthenticated `POST …/close-remaining` → **401** (was 404); `…/returns` and
   `…/release-for-replan` → still **404**; refund routes → 401; `grep` shows exactly one `CLOSE_REMAINING` enable
   and no `RECEIVE_RETURN`/`RELEASE_FOR_REPLAN`; classes load; no PHP errors; `partial_delivery_closures` still 0.
5. **No test closure on production.**

### Recovery
* **Stop future closures:** apply `patches/routes.php.P4_DISABLE_future_closures.diff` (or restore the pre-P4
  `routes.php` backup only if nothing else has changed `routes.php` since). The route 404s and the UI hides the
  button in the same step.
* **This does NOT undo existing closures.** Closure rows, any credit notes issued against them, any refunds, and
  all P11/P12 financial logic stay exactly as they are — they record real business events. Do not delete or edit
  them; a genuinely mistaken closure is a separate, reviewed data correction.
* **Never** restore a database backup over later transactions. No P11/P12 file is touched by P4 or its recovery.

### Owner checklist
**A. Read-only, right after deployment (no clicks that save):** Orders and Order Detail load; on a partly delivered
order whose trip is completed, Delivery Reconciliation now shows **Close Remaining Quantity** (do not confirm it);
no Receive Return / Release for Re-plan actions exist; Payment and Credit note cards unchanged.
**B. First genuine closure — only when the business actually needs it:** on a real partly delivered order whose
remainder will never be delivered, close exactly that quantity with a real reason. Check: status "Closed with
Shortfall", remaining 0, order still OUT_FOR_DELIVERY, delivered qty/stock/payments/invoice unchanged, no credit
note created.
**C. Separate decisions, NOT authorized by deploying P4:** issuing a credit note for the closed quantity; recording
any refund (only after an actual cash/bank payout, with its voucher/UTR). Each is its own deliberate action.

### Approval wording (P4 only)
> "GO — I authorize production deployment of P4_enable_7e4_closure only: applying `patches/routes.php.diff`
> (sha256 f63e1f21…) to the live `routes.php` (4fc7ed63…), expected result 68185568…, which adds the SUPER_ADMIN
> `POST /orders/{id}/delivery-reconciliation/close-remaining` route and the CLOSE_REMAINING capability. No PHP,
> migration or frontend change. No test closure, credit note, payment or refund on production. P5 and P6 remain
> unapproved."

---


**2026-09-26 — chain re-verified after P11 rev. 3.** This package's `patches/routes.php.diff` is UNCHANGED and
still applies cleanly after P11's (re-verified against a fresh read-only copy of live `e6718b3e…`). The end of the
P11 → P4 → P5 → P6 chain is now `c5aaa4d0d6cfdbad…` (was `11cab123…`) solely because P11's own route comment was
corrected. P11 now also enforces the collectible-amount payment limit and invoice billing basis before this package.

**Purpose / scope.** One route + its capability flag; **no other file changes**. **What it does.** A SUPER_ADMIN permanently closes the undeliverable remainder of a partly delivered OUT_FOR_DELIVERY order (the plan must be COMPLETED or the order unassigned). Writes only `partial_delivery_closures` + `audit_logs`; no stock, invoice, payment, plan or order-status change. It is the **only** source of credit-note eligibility.

**Baseline to verify before ANY package** (production 2026-09-21): `src/` = 67 files unchanged since the assessed 7G3 baseline; `src/routes.php` sha256 `f3b5dbf85a6b1749a3883f4d731ec537c7a22453185a12feba0447579e5e8414`; live `public_html/index.html` = 7G4 `115955ce77b6b5828b6aa8525db4a63cf5f2216c7b951d8d960ccc6b0935afda`. If any differs, STOP and re-baseline (a package is only valid against the baseline it was built from).

## Dependencies
P1, P2 (M1–M4; M3 is the closure key), P3. The Delivery Reconciliation UI already contains the control, hidden by the capability gate; it appears only when the backend reports `closeRemaining: true`, i.e. only when this route exists (both come from the same line pair in `routes.php`).

**2026-09-25 — NEW HARD DEPENDENCY: `P11_refund_register` must be deployed BEFORE P4.** Owner decision of
the same date (`BUSINESS_DECISION_credit_note_and_payment.md`): excess payments created by credit notes are
handled by recording completed external refunds in SADMS. P4 is the package that makes credit notes
issuable at all (it is the only writer of `partial_delivery_closures`, the sole source of credit-note
eligibility), so **activating P4 first would create the exact financial situation — a retailer owed money
back — that SADMS would then have no way to record as repaid.** Verified in code 2026-09-25:
`CreditNoteService::issue()` contains no payment-position check of any kind, so nothing would stop or even
flag it. P11 ships the `refunds` table, the refund-due calculation, and the Admin screen that shows it.

**Revised deployment order: `… → P8 → P10 → P11 → P4 → P5 → P6`.** P4's own `patches/routes.php.diff` was
re-verified on 2026-09-25 against the live `routes.php` **with P11's patch already applied** — it applies
cleanly with zero conflicts, and the full P11 → P4 → P5 → P6 chain reproduces the integrated local
`src/routes.php` byte-for-byte (`11cab123d13355…`). See `P11_refund_register/MANIFEST.md` for that proof.

## Inventory
| File | sha256 | Action |
|---|---|---|
| `src/routes.php` | `7563e64cd513…` | TARGETED PATCH of routes.php — see patches/routes.php.diff (adds `POST /orders/{id}/delivery-reconciliation/close-remaining` and its Capabilities::enable line only) — **`7563e64cd513…` is the checksum of this package's own full `files/src/routes.php` snapshot, built BEFORE P10 existed; see the 2026-09-24 correction below for the checksum that actually matters now.** |

**2026-09-24 correction — P10 deployed ahead of this package; `files/src/routes.php` is now STALE and
must NOT be deployed as a raw file copy.** The release order was revised to `... → P8 → P10 → (P4 deferred:
paid-invoice policy unresolved) → P5 → P6`. This package's own full-file `files/src/routes.php` snapshot
(sha256 `7563e64cd513a94eca57642a6d95e20e1f159b3fb791da44e8595395ea7b74c6`) was built against a routes.php
state that does **not** include P10's two report routes — deploying it wholesale (instead of the patch)
would silently discard them. **Do not deploy this package's `files/src/routes.php` under any circumstance
now.**

**`patches/routes.php.diff` remains valid and was reverified, not assumed** — applied directly (dry-run,
then for real) against a locally reconstructed copy of the ACTUAL live routes.php (confirmed byte-identical
to production, `773de564549c…`) with P10's own `routes.additions.patch` already applied on top: applied
cleanly, zero conflicts, resulting file `php -l` clean. **New expected result checksum, for this revised
order, is `e1be7530fe50534350b81f585fd06d842c70fad2587923c17be4c9d2639f4e2e`** (live routes.php + P10's patch
+ this package's own patch) — record this as the target to verify against at actual deployment time, not
the old `7563e64cd513…` full-file checksum, which no longer represents any valid deployment state. This
package is not authorized for deployment regardless (paid-invoice policy unresolved) — this correction is
preparation only.

**Owner decisions before real use:** (1) credit note on an already-paid invoice — `BUSINESS_DECISION_credit_note_and_payment.md`; note that 7G2 issuance is already live, so **the first closure makes a real credit note issuable immediately** and a credit note is a financial document that a route rollback does not undo; (2) cancel policy for partly delivered orders (see below — cancelling after a closure restores the full ordered quantity to stock; guard proposed, needs approval).
**Real-transaction QA (owner, only when a genuine closure is needed):** close a real remainder; confirm `CLOSED_WITH_SHORTFALL`, remaining 0, order still OUT_FOR_DELIVERY, no stock/payment/invoice change. No synthetic closure.

## Steps
1. Verify baseline = the previous package's end state; back up `src/routes.php`. 2. Apply the package `routes.php`; `php -l`. 3. Read-only: unauthenticated `POST …` → **401** (was 404); the other unreleased routes unchanged. 4. No frontend deploy needed. 5. Owner QA.

**2026-09-25 wording clarification — deployment verification vs. a real transaction are two separate acts,
never one.** Step 3 only proves the route now exists (404 → 401 for an unauthenticated caller) — it must
**never** be read as "the route becomes reachable without authentication," and it does not touch any
business data. A caller authenticated as the wrong role must still get 403, unchanged by this deployment —
that is a pre-existing `Auth`/route-role check, not something this package alters, and is worth a one-off
read-only confirmation the same day (any non-SUPER_ADMIN token → 403). Step 5 (a real closure) is a
**separate, deliberate, owner-initiated action on a genuine order** — never performed merely to produce a
200 as "proof the deployment worked." Verification and a real transaction must not be the same request.

## Verification — kept separate
* **Local (done, PHP 8.2 + MariaDB):** the feature's own suites + chained acceptance suite; package routes.php loaded by the real autoloader enables exactly `closeRemaining` (and the earlier ones); frontend gate matrix in real Chromium (mocked API).
* **Production read-only:** 401 on the route; capability visible only to an authenticated read (owner).
* **Authenticated / real-transaction:** owner only, genuine business events only.

## 2026-09-25 status — P4/P5/P6 local work resumed and completed; still not deployed

**Baseline reconfirmed live (read-only SSH), byte-for-byte:** `routes.php` `e6718b3e72a066c…` (0 matches for
`closeRemaining`/`receiveReturn`/`releaseForReplan` — P4/P5/P6 still fully deferred); `public_html/index.html`
`43ab2af22f53b317…` — **this is P10's capability-aware frontend candidate, confirmed still live**, not 7G4.
`VehiclePlanSummaryController.php` `c7729b920717…` (Client Report layout change), `CompanyController.php`
`425f61d6c51b…` (P9 guard), `OrderService.php` `7415f493df64…` (P9), `RetailerController.php`/
`DashboardController.php` (P8) all match their recorded targets exactly. Nothing drifted since the last
deployment.

> **2026-09-25 update (export fixes deployment):** `VehiclePlanSummaryController.php` changed on production at
> 2026-09-24T21:05:35Z to **`86d40235d51b…`** (authorized, recorded in `DEPLOYMENT_LOG.md`). When reconfirming
> this baseline before P4, expect `86d40235…` for that file, not `c7729b920717…`. No other file above changed.
> P4 does not ship this controller.

**This corrects the rollback note below**: because the capability-aware frontend (not 7G4) is now confirmed
the live one, restoring the backed-up `routes.php` at rollback time genuinely does hide the control in the
same step — the caveat about 7G4's own heuristic-gated button no longer applies to the current production
state. It would only re-apply if production's frontend were ever rolled back to 7G4 independently of this
route.

**Local verification this session (production-compatible PHP 8.2/MariaDB 11.8.9 stack):** the full P4/P5/P6
delivery-reconciliation/return/replan/release test family — 37 files, 635 checks, 0 failures — including the
real-HTTP-concurrency double-close/idempotent-replay checks (`test_delivery_reconciliation_close_remaining.php`
checks 55/56), the acceptance chain's exact partial-delivery → close → credit-note → return → release →
redispatch → final-delivery sequence (`test_acceptance_end_to_end.php` S3), and the owner-decision
demonstration (S7). Three genuine local-test-database schema gaps (columns real production already has:
`retailers.gstin`, `retailer_addresses.{label,address_line2,accuracy,location_captured_at,created_at,updated_at}`,
`orders.{placed_by_user_id,source,expected_date,item_count,notes,created_at,updated_at}`) were found and
closed to match production's real `SHOW CREATE TABLE` output exactly — not application bugs, purely stale
local fixture schema; see the session's file-change list for the full list of edited test-bootstrap files.

**Policy now DECIDED (2026-09-25)**: the paid-invoice credit-note question in
`BUSINESS_DECISION_credit_note_and_payment.md` is resolved — a minimal in-system refund register, built and
fully tested locally as `P11_refund_register`, which **must be deployed before this package**. **Still not
authorized for deployment**: P11/P4/P5/P6 all require a separate, explicit go/no-go from the owner.

## Rollback — three questions (evidence: `RECOVERY_MATRIX.md`)
* **Disable future access:** restore the backed-up `routes.php` → route 404 and the capability turns off in
  the same step. **2026-09-25 reconfirmed**: the live frontend is the capability-aware P10 candidate (not
  7G4), so this claim now holds without qualification — see the status note above for the historical caveat
  this replaces.
* **Restore compatible code:** the code is P3's; see the P3 manifest for going below P3 (and, for P6, the asymmetry above).
* **Business data already written:** **not undone by any rollback.** Closures / returns (stock) / releases are permanent facts by design (no reverse route); correcting one is a reviewed, scoped DB fix from a scratch restore — `docs/OPERATIONS.md`. Guarded schema rollbacks refuse while such rows exist. Risk: low for the route; the consequence of the first real use is permanent, so QA it with a genuine event only.
