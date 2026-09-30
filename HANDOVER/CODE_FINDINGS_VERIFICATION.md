# SADMS — Verification of Code Findings OBS-1, OBS-2 and OBS-10

**Date:** 2026-09-29 · **Handover package version:** 1.4 · **P18 DEPLOYED 2026-09-29 13:20Z (Driver/Super Admin verified; executive/retailer checks pending)** · **Status of fixes:** **fixed locally (package P18), not deployed, not client-approved** — see [§ Status after P18](#status-after-p18-2026-09-29)

[← Handover index](README_HANDOVER.md) · [Technical guide](TECHNICAL_ARCHITECTURE_AND_MAINTENANCE.md) · [Requirements and status](REQUIREMENTS_AND_DELIVERY_STATUS.md) · [Evidence](EVIDENCE_REGISTER.md)

## Summary

| Finding | Verdict | Occurred on production? | Decision needed from |
|---|---|---|---|
| **OBS-1** Driver can read unrelated orders, documents, payments and sales reports | **CONFIRMED** | Unknown — ordinary API reads are not logged; no document print by a driver is recorded | Owner: may drivers see invoices/challans of their own assigned deliveries? |
| **OBS-2** Partial delivery + manual **Delivered** double-counts | **CONFIRMED** | **No** — 0 item-level deliveries exist | Owner: when should a partially delivered order count as Delivered? |
| **OBS-10** Executives/retailers can cancel dispatched orders; UI shows actions the server refuses | **CONFIRMED** (both parts) | **Yes** — 11 orders cancelled after dispatch by Sales Executives (2026-09-04 → 09-17) | Owner: from which statuses may executives and retailers cancel? |

## How this was verified

* **Code:** production-identical source (83/83 backend files identical to production on 2026-09-29, E01-c).
* **Isolated tests:** a scratch copy of `apps/api-php` (unchanged `src/`, `public_html/index.php`, `routes.php`) served by `php -S` against a new **local** database `sadms_obs_verify_test` (structure only, synthetic tenant, users, shops, product, vehicle, plan, targets and one synthetic incentive rule). All users signed in through the real `POST /auth/login`; every call used a real JWT through the real front controller. **35 of 35 checks** behaved as described below, including 12 negative controls. A frontend test rendered the real Order details page per role (**2/2**).
* **Production:** read-only counts only (no transaction created or changed).
* **Evidence files:** [`evidence/OBS_VERIFICATION_2026-09-29/`](evidence/OBS_VERIFICATION_2026-09-29/) — `verify_obs.php`, `verify_obs_output.txt`, `OBS10_roleButtons.test.tsx`, `OBS10_roleButtons_output.txt`, `SHA256SUMS`. Check IDs below (e.g. 1.1) refer to lines in `verify_obs_output.txt`.

---

## OBS-1 — Driver access to unrelated business data

**Verdict: CONFIRMED.**

**Exact conditions and affected role.** Any signed-in **Driver** account (active user with an active driver profile), whether or not it has plans assigned. It affects data of **every order in the company**. Sales Executive and Retailer accounts are **not** affected (they are row-filtered — controls 1.C).

| Endpoint (route roles `'*'`) | Driver result | Check |
|---|---|---|
| `GET /orders` | 200 — every order in the company (5 of 5 synthetic orders, incl. an unrelated shop's) | 1.1 |
| `GET /orders/{id}` (unrelated order) | 200 — full detail: shop, lines, prices, totals | 1.2 |
| `GET /orders/{id}/invoice` | 200 | 1.3 |
| `GET /documents/orders/{id}/invoice.pdf`, `purchase-order.pdf`, `challan.pdf` | 200, PDF | 1.4 |
| `GET /orders/{id}/payments` | 200 — payment amounts and methods | 1.5 |
| `GET /reports/sales`, `/reports/dimensions` | 200 — company-wide sales by shop | 1.6, 1.7 |
| A driver with **no** plans reading another driver's order | 200 | 1.8 |
| Controls: `/payments`, `/reports/payment-summary`, `/retailers`, `/dashboard/summary`, `/products`, credit notes, reconciliation, status change | **403** (correctly refused) | 1.C |

**Intended vs unintended access.** The intended driver access is documented in the code and is limited to the Driver Portal: `routes.php` lines 159–173 ("DRIVER only… entirely separate"), `App.tsx` (DRIVER explicitly excluded from `/orders`, `/products`), and the P16 note in `OrderController::store`. The driver screens call only `/driver/*`, `/evidence/{id}/view`, `/notifications`, `/events` and `/auth/*` (code search of the driver pages and hooks). Therefore the reads above are **unintended**. Notifications and the live-event stream are per-user and are **not** affected.

**Code references.** `src/routes.php` lines 290–294 (orders), 314 (payments read), 367–368 (reports), 410–412 (documents) — all `['*']`; `src/Core/Auth.php` `orderScope()` — `default => ['', []]` gives roles other than Sales Executive/Retailer no row filter; `src/Domain/OrderFilter.php` lines 100–105 (same pattern for reports).

**Production occurrence.** Cannot be determined: ordinary reads are not logged. The audit log records document prints; **no print by a driver account exists** (driver audit rows: arrivals 5, delivered 3, failed 2, proof uploads 8). One driver account is active.

**Business impact.** A driver login (or a lost driver phone that is still signed in — drivers are not limited to one device) exposes all customers' order values, invoices, payment records and company sales figures. It does not allow changes.

**Recommended minimal correction** (not implemented):
1. In `routes.php`, change the roles of the nine read routes above from `['*']` to `['SUPER_ADMIN', 'SALES_EXECUTIVE', 'RETAILER']` (the roles the screens already use).
2. Defence in depth: make `Auth::orderScope()` and `OrderFilter` return an always-false condition for any role without an explicit rule, so a future role cannot inherit company-wide access.
3. Add a regression test with a driver token for every `'*'` route (reuse `verify_obs.php` section OBS-1). The driver app does not call these routes, so no driver screen should change — confirm with the existing driver tests.

**Decision needed (owner).** Should drivers be able to open or print the **invoice or challan of orders on their own dispatched trips** (e.g. to hand over at the shop)? If **no**: apply the correction above. If **yes**: instead of refusing, scope driver access to orders on plans assigned to that driver (slightly larger change).

---

## OBS-2 — Partial delivery followed by manual Delivered

**Verdict: CONFIRMED.**

**Exact conditions.** (1) A driver records an **item-level** delivery that leaves quantity undelivered (order stays **Out for Delivery**); then (2) a **Super Admin** presses **Delivered** on Order details. Step 2 is offered by the screen (`allowedTransitions` = Delivered, Cancelled — check 2.2) and accepted by the server (2.3). Only Super Admin can do step 2.

**Observed (synthetic: 10 bags × ₹100, 1 kg each; 6 delivered, 4 rejected):**

| Figure | After driver's partial delivery | After manual Delivered | Correct value |
|---|---|---|---|
| Executive target achieved, KG | 6 | **16** | 6 (or 10 if the remainder were really delivered) |
| Executive target achieved, revenue | ₹600 | **₹1,600** | ₹600 |
| `retailers.outstanding_amount` (legacy lifetime column) | ₹600 | **₹1,600** | ₹600 |
| Incentive (synthetic ₹1/kg rule) | ₹0 (order not Delivered) | **₹10** (full 10 kg) | ₹6 under a "delivered quantity" policy |
| Credit exposure (used by the credit-limit check) | — | ₹600 | ₹600 — **not affected** (2.8) |

The cancellation guard correctly blocks cancelling the partially delivered order (2.C).

**Code references.** `src/Domain/OrderService.php` lines 336–345: `transition()` to DELIVERED calls `creditTargets()` (full order weight/revenue) and `addOutstanding()` (full order total) unless `$skipDeliveredFinancials` is true; `src/Http/Controllers/OrderController.php` `transition()` never passes it; `src/Domain/DriverPortalService.php` lines 1246–1262 credit delivered quantities incrementally and pass `true` only on the driver's own final attempt; `src/Domain/IncentiveEngine.php` `aggregate()` sums `order_items` (ordered quantities) for any order with status DELIVERED; `src/Domain/DeliveryReconciliationService.php` (closure "never marks the order DELIVERED").

**Production occurrence.** None: **0** orders have item-level delivery rows (2026-09-29). No historical data needs correcting.

**Business impact.** Once item-level partial delivery starts being used, a single manual Delivered click would overstate the executive's target achievement and the shop's legacy delivered total, and incentives would pay on the undelivered quantity. There is also a related policy gap: an order whose remainder is **closed** stays **Out for Delivery** forever, so it never counts for incentives at all.

**Recommended minimal correction** (not implemented): in `OrderService::transition()` (or `OrderController::transition()`), refuse a manual `DELIVERED` when the order has any `delivery_event_items` rows, with a message pointing to Delivery Reconciliation; hide the **Delivered** button in that case. Test: the OBS-2 section of `verify_obs.php` must then show 403/422 at 2.3 and unchanged figures.

**Decision needed (owner).** When part of an order is closed or rejected, should the order (a) stay **Out for Delivery** (current behaviour; never counts for incentives), (b) become **Delivered** automatically once nothing remains, counting **only delivered quantity** for targets/incentives, or (c) something else? Until decided, staff should not press **Delivered** on a partially delivered order (client manual §5.10).

---

## OBS-10 — Cancellation by executives/retailers, and refused actions shown on screen

**Verdict: CONFIRMED (both parts).**

### Part A — cancellation after dispatch

**Exact conditions.** A **Sales Executive** (own orders) or **Retailer** (own shop's orders) may cancel an order in **any** status before Delivered, including **Dispatched** and **Out for Delivery**. Guards still apply: refused if an unreversed payment exists or any item was delivered, returned or closed. Other executives' orders are hidden (10.C).

**Observed.** Executive cancelled own Dispatched order → 200; stock restored (+3) while the goods are on the truck; the **tax invoice remains issued** (10.3). Retailer cancelled own Out-for-Delivery order → 200 (10.4).

**Production occurrence (read-only, 2026-09-29).** Sales Executives cancelled **11** orders after dispatch (3 from Dispatched, 8 from Out for Delivery; 2026-09-04 → 2026-09-17). The Super Admin cancelled 157 after dispatch (2026-09-05 → 09-28). **All 168 of these cancelled orders still carry an issued tax invoice**, and no credit note exists for any of them.

**Code references.** `src/Domain/OrderStatus.php` `PERMITTED_BY_ROLE` (`SALES_EXECUTIVE`/`RETAILER` → `CANCELLED`, no from-status limit) and `TRANSITIONS` (Cancelled allowed from every status up to Out for Delivery); `OrderController::transition()` checks the role and the row scope only; `OrderService::transition()` restores stock for Dispatched/Out-for-Delivery cancellations.

**Business impact.** Field staff or shops can cancel goods already loaded or on the road; stock is increased before the goods are physically back; the order drops out of sales reports while its tax invoice stays issued. The 168 invoiced-then-cancelled orders are an accounting question (whether each needs a credit note or other treatment) for the owner and their accountant — **no data was changed**.

**Recommended minimal correction** (not implemented): in `OrderController::transition()`, allow Sales Executive/Retailer cancellation only from the statuses the owner approves (e.g. Pending and Approved), returning 403 otherwise; add tests.

### Part B — actions shown but refused

**Exact conditions.** Order details renders every status in `allowedTransitions` as a button for every role, and the API builds that list from the state machine without considering the role.

**Observed.** For an executive's Dispatched order the API returns `["OUT_FOR_DELIVERY","CANCELLED"]` (10.1); pressing **Out for Delivery** returns 403 "Your role cannot move an order to out for delivery." (10.2). The rendered page shows **Out for Delivery** and **Cancel** to both Sales Executive and Retailer (frontend test, 2/2).

**Code references.** `src/Http/Controllers/OrderController.php` line 152; `apps/web/src/pages/OrderDetailPage.tsx` lines 198–201 and 235–248.

**Business impact.** Confusing error messages for field staff; no data risk.

**Recommended minimal correction:** in `OrderController::show()`, intersect `allowedTransitions` with `OrderStatus::PERMITTED_BY_ROLE[role]` (one line; the screen then shows only permitted buttons). Combine with Part A once the policy is decided.

**Decision needed (owner).** From which statuses may Sales Executives and Retailers cancel (current: any status before Delivered)? And, with the accountant: how should the 168 cancelled orders that carry issued tax invoices be treated?

---

## Also found during this work

**OBS-11 — real personal data in test files.** Four test files in the working tree (`apps/api-php/test_phone_validation.php`, `apps/web/test/ChangePasswordPage.test.tsx`, `apps/web/test/changePasswordFlow.test.tsx`, `apps/web/test/AttendancePage.gpsErrors.test.tsx`) contain a real staff member's name, a real company e-mail address (the e-mail domain used by 14 production users) and phone-like numbers. They were replaced with synthetic values **in the recovery archive and Git-prepared copy only** (tests still pass: 18/18 and 19/19). The developer's working tree is unchanged and should be sanitised the same way before it is ever committed elsewhere.

---

## Status after P18 (2026-09-29)

Minimal fixes are prepared in the working tree and packaged separately as
`.release-audit/release-packages/P18_handover_safeguards/` (baseline copies, exact files, diffs, tests, checksums,
proposed deployment and rollback). **Not deployed; the rules are proposals awaiting the client's decision.**

| Finding | Local fix | Test evidence | Still open |
|---|---|---|---|
| OBS-1 | Nine order-data read routes limited to Super Admin / Sales Executive / Retailer; row scope default-deny for any other role | `test_handover_safeguards.php`: all 9 routes → 403 for the assigned driver, another driver and a cross-tenant driver; driver trip workflow, sign-in, notifications unchanged; admin/executive/retailer access and ownership limits unchanged. Same test fails 36 driver checks on the production baseline | Client decision on driver access to documents of its own trips (proposal in the P18 manifest) |
| OBS-10 | Executives/retailers may cancel only Pending/Approved/Packed orders without an invoice (checked under the order lock); buttons follow the server | Allowed before dispatch; 403 after dispatch, out for delivery, or once invoiced; status, stock, invoice, payments, balance, history and stock movements unchanged on refusal; ownership limits unchanged; frontend 4/4 | Client confirmation of the boundary; **Super Admin cancellation after dispatch still restores stock and leaves the invoice** (reported, not changed) |
| OBS-2 | Whole-order Delivered refused once item-level deliveries exist (manual and driver API paths); button hidden | Partial → remainder on the same trip → Delivered with kg 10 / ₹1,000 / incentive 10; replay and repeats change nothing; return + closure leaves kg 6 / ₹600 / incentive 0; release → new trip → Delivered with correct totals and no second invoice | An order whose remainder is **closed** can never become Delivered (policy gap, existed before P18); incentive basis decision |

Tests that were updated because they asserted the old behaviour (originals kept in `P18…/baseline_tests/`):
`test_delivery6e3b.php` checks 11 and 13 used a **Driver** as the example non-admin order reader — now a Retailer
reading its own order, plus assertions that a Driver sees nothing; `test_document_credit_note.php` check 32 asserted
the three document routes were `['*']` — now asserts the order-reader roles.

**Release readiness (v1.3):** P18 also passes on PHP 8.2.33 + MariaDB 11.8.9 (72/72 affected files) and its six-file swap was tested state by state. Deployment steps, rollback, post-deployment checks, the remaining Super Admin cancellation path (P19 proposal) and the closed-shortfall decision are in [RELEASE_READINESS_P18.md](RELEASE_READINESS_P18.md).
