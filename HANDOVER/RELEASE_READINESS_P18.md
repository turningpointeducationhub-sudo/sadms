# SADMS — Release Readiness: P18 Safeguards

**Date:** 2026-09-29 · **Handover package version:** 1.4 · **Status: P18 APPROVED (decisions 1–3) and DEPLOYED 2026-09-29T13:20:41–13:20:59Z. Driver and Super Admin verified in production; Sales Executive and Retailer checks pending.**

[← Handover index](README_HANDOVER.md) · [Code findings](CODE_FINDINGS_VERIFICATION.md) · [Requirements and status](REQUIREMENTS_AND_DELIVERY_STATUS.md)

Package: `.release-audit/release-packages/P18_handover_safeguards/` (preserved as `P18_handover_safeguards_2026-09-29.tar.gz` + `.sha256` in the private recovery folder). Separate proposal, **not** part of P18: `.release-audit/release-packages/P19_PROPOSAL_admin_cancel_boundary/`.

---

## 1. Status at a glance

| Item | Implemented locally | Tested locally | Tested on PHP 8.2.33 + MariaDB 11.8.9 | Approved by client | Deployed | Verified in production |
|---|---|---|---|---|---|---|
| **P18** OBS-1 driver data access | Yes | Yes | **Yes** | **Yes** (decision 1) | **Yes** 2026-09-29 13:20Z | **Yes** — Driver 403 on all 9 routes; own trips 200; Super Admin 200 (owner check 23/23) |
| **P18** OBS-10 executive/retailer cancellation | Yes | Yes | **Yes** | **Yes** (decision 2) | **Yes** | **Partly** — production code, data and error log checked; executive UI S1–S5 verified locally only (production UI pending the executive's phone); retailer blocked (no active retailer login) |
| **P18** OBS-2 manual Delivered after partial delivery | Yes | Yes | **Yes** | **Yes** (decision 3) | **Yes** | Not observable yet (no partial delivery exists); covered by isolated tests |
| **P19 proposal** — no cancellation after dispatch/invoice for *any* role (incl. Super Admin) | Yes, **in a separate package only** (not in the working tree) | Yes (14/14; P18 test 106/108 — the 2 expected admin checks change) | No | **No** | No | No |
| Closed-shortfall completion (§3) | **No** — design only | No | No | Decision needed | No | No |
| Driver access to documents of own trips | **No** — design only (P18 manifest) | No | No | Decision needed | No | No |

---

## 2. The remaining Super Admin cancellation path (plain language)

After P18, only the **office (Super Admin)** can still press **Cancel** on an order that has already been **dispatched** or is **out for delivery**. When that happens today:

* SADMS puts the **whole ordered quantity back into stock**, even if the goods are still on a vehicle or were delivered, lost or damaged.
* The **tax invoice created at dispatch stays issued**. Nothing credits it, and the order vanishes from sales reports.
* This has happened **157 times** in September (plus 11 by executives). All 168 of those orders still carry an issued invoice (restricted reconciliation report, E52).

**P19 proposal (separate, minimal, not applied):** the same rule for everyone — nobody may cancel once an order is dispatched or invoiced. Office cancellation of Pending, Approved and Packed orders stays as it is. The Cancel button disappears on dispatched orders and the server refuses with a message that points to the supported alternative. Diff: 2 files, 13 changed lines on top of P18.

| Legitimate situation that P19 would block | Supported alternative (already in SADMS) | Limitation |
|---|---|---|
| Whole order refused at the shop on a planned trip | Driver records 0 delivered / all rejected → complete trip → **Receive Rejected Return** (Restock or Written off) → **Close Remaining Quantity** → **Issue credit note** | None — fully supported |
| Trip abandoned (vehicle breakdown); goods to go again later | Complete trip → **Release Remaining for Re-planning** → new trip | Stock is taken again only for goods that came back; no second invoice |
| Order dispatched **by hand** by mistake; goods never left (9 historical cases within 1 hour) | Move to Out for Delivery → **Close Remaining Quantity** (all) → **Issue credit note** (full) → payment status CREDITED → **Product → Add stock → Adjustment +qty** with a remark (tested: X1–X5) | Four manual steps; a credit note is issued for every mistaken invoice (accountant must agree this is the right treatment) |
| Customer cancels after dispatch and goods come back **without** a driver rejection record (hand-dispatched, or Failed/Skipped on a trip) | Close Remaining Quantity → credit note → stock Adjustment | Stock correction is manual; no "Receive Return" record links the goods to the order |

P19 does **not** add a return or accounting workflow and does **not** touch historical records. Decision needed: adopt P19 (hard block), keep today's office cancellation, or ask for a controlled override (e.g. office-only, reason required, no delivery or payment recorded) — the override would be a new small change.

---

## 3. Closed shortfall — the decision needed (example)

**Example:** ordered **10 kg** (10 bags × 1 kg at ₹100 = ₹1,000, 0% GST for simplicity); delivered **6 kg**; the remaining **4 kg** rejected, received back and **closed**. The "existing" column was measured on the P18 code with synthetic data (`P19_PROPOSAL…/evidence/test_p19_proposal_output.txt`). Production has **no** order in this situation yet.

| Aspect | Existing behaviour (today, and with P18) | Proposed behaviour | Client decision |
|---|---|---|---|
| **Order status** | Stays **Out for Delivery** permanently; reconciliation shows "Closed with Shortfall". (Before P18 the office could press Delivered, which double-counted; P18 blocks that) | When delivered + closed = ordered on every line, the order becomes **Delivered** automatically, **without re-crediting any value** | **D1:** keep Out for Delivery, or auto-complete to Delivered? |
| **Stock** | −10 at dispatch; **+4 only if** the returned bags are received as **Restock** (Written off = no change); closure never changes stock. Result in the example: net −6 | Unchanged | none |
| **Invoice / credit note** | Invoice ₹1,000 **never changes**. Closing makes the 4 kg *eligible* for a credit note; the credit note (₹400) is a **separate, manual** office action. After it: net receivable ₹600 | Unchanged (credit note stays manual) | **D2:** should closing a shortfall require/prompt a credit note? (Accountant input) |
| **Money owed / payment status** | Before credit note: ₹1,000 outstanding; after: ₹600 | Unchanged | none |
| **Sales-report revenue** | **₹1,000 / 10 kg** — reports count ordered lines of Approved-to-Delivered orders and do **not** deduct credit notes (measured before and after the credit note) | Unchanged unless decided | **D3:** keep ordered-basis sales reports, or report net of closures/credit notes (a code change)? |
| **Executive target achievement** | **6 kg / ₹600** (credited per delivered quantity) | Unchanged (auto-complete does not re-credit) | none |
| **Incentive** | **₹0** — incentives count only Delivered orders, and this order is never Delivered | Depends on D1 and D4 | **D4:** if auto-completed, count (I1) the **ordered 10 kg** — what the current engine does for any Delivered order, overpaying 4 kg; (I2) the **delivered 6 kg** — needs an incentive-engine change; or (I3) exclude such orders (0, today's effective result) |

No incentive policy has been chosen. D1 and D4 must be decided together.

---

## 4. Deployment safety

**Can the six-file swap expose inconsistent behaviour?** Each file is replaced by an atomic rename, but the six files cannot be swapped in one atomic step on this hosting layout (`src/` is a plain directory, not a symlinked release; converting it is a layout change with its own risk). The server's PHP cache re-reads each changed file on its own ≤ 2-second timer (`opcache.validate_timestamps=1`, `revalidate_freq=2`, read on the server CLI; web settings assumed the same — verify in hPanel). Two measures make every reachable state safe:

1. **Dependency order.** Tested order: `OrderStatus.php` → `OrderService.php` → `Auth.php` → `OrderFilter.php` → `OrderController.php` → `routes.php`. The P18 scenario (108 checks) was run after **each** step: **no HTTP 500 and no PHP fatal error in any intermediate state**. Protection only increases step by step (failures 51 → 51 → 42 → 42 → 42 → 37 → 0). Negative control: the new `OrderController.php` on the old domain files gives **6 HTTP 500s** (calls to methods that don't exist yet), which is why the order matters.
2. **Pauses.** Because each file is re-read independently, wait **≥ 5 seconds** after `OrderStatus.php` (so `OrderService.php` never runs against the old one) and again before `OrderController.php`. The three steps: (a) OrderStatus → wait; (b) OrderService, Auth, OrderFilter → wait; (c) OrderController → wait → routes. Total under a minute.

**Maintenance window:** not required. Recommended: a quiet period (e.g. evening IST), announced to the office. During the minute of the swap, a driver could still read order data until `routes.php` is swapped (same as today), and executive cancellations are blocked from step (b).

**Rollback compatibility:** rollback = restore the six backed-up files in the **reverse** order with the same pauses: routes → controller → OrderFilter/Auth/OrderService → OrderStatus. This passes through the same intermediate states that were tested. P18 adds **no columns, tables, migrations or stored values**, so any data written while P18 is live is read by the old code without change.

**Rollback re-opens the known vulnerabilities:** drivers can again read all orders, invoices, payments and sales reports (OBS-1); executives and retailers can again cancel dispatched orders (OBS-10); the office can again double-count a partially delivered order (OBS-2).

**Data:** P18 contains **no migration and no historical correction** — the 168 invoiced cancellations, stock and balances are untouched. After deployment, normal use keeps writing business data (orders, payments, deliveries, logins, audit rows) exactly as today. A rollback does not undo those writes, and does not need to.

---

## 5. Deployment checklist (for use after approval)

| # | Step | Who | Done |
|---|---|---|---|
| 1 | Client approves the three P18 rules (decision sheet §7, items 1–3) in writing | Client | ☐ |
| 2 | Check that the P18 package matches its checksums (`shasum -a 256 -c SHA256SUMS`) | Developer | ☐ |
| 3 | Preflight (read-only): the 6 production files still equal `BASELINE_SHA256SUMS`; site 200; `/api/v1/auth/me` 401 JSON | Developer | ☐ |
| 4 | Backup: `~/sadms_release_backups/pre_p18_<UTC>/` — 6 files with modes + `BACKUP_SHA256SUMS`; record live routes/index hashes | Developer | ☐ |
| 5 | Upload the 6 files to staging names beside their targets; verify SHA-256; `php -l` each on the server | Developer | ☐ |
| 6 | Swap in 3 steps with ≥ 5 s pauses (§4) | Developer | ☐ |
| 7 | Read-only checks: hashes = package; lint all `src`; `/` 200; unauthenticated `/api/v1/orders` 401; error log quiet 10 min | Developer | ☐ |
| 8 | Owner runs `post_deploy_readonly_check.sh` (Super Admin + Driver) — expect all PASS | Owner | ☐ |
| 9 | Browser checks for executive and retailer on **their own** devices (§6.2) | Owner + staff | ☐ |
| 10 | Record in `DEPLOYMENT_LOG.md`; mark "Deployed" and, after 8–9, "Verified in production" | Developer | ☐ |
| R | Rollback if any check fails: reverse order with pauses; re-run step 7 | Developer | ☐ |

---

## 6. Post-deployment checks (existing, owner-authorised accounts only)

No live orders are created and no cancellation or delivery is attempted on real records. Mutation behaviour (refused cancellations, blocked Delivered, the cross-tenant cases) is proven only in the isolated tests (§8).

### 6.1 Script (Super Admin + Driver)

`P18_handover_safeguards/post_deploy_readonly_check.sh`, run by the owner on their own computer.
* Hidden credential prompts; nothing is echoed or saved; tokens stay in memory. Output = route label + HTTP status.
* After the two sign-ins it makes GET requests only. Sign-in writes normal session and login rows.
* Checks: driver **403** on all 9 routes; driver `/auth/me`, notifications, own trip list, own trip detail **200**; Super Admin **200** on orders, order detail, payments, invoice, bill, challan, invoice PDF, sales reports, vehicle plans.
* Validated on synthetic data: 23/23.
* **Do not** use it with Sales Executive or Retailer accounts: signing in would sign that person out of their own phone.

### 6.2 Browser checks (on each person's own device)

| Role | Check | Expected |
|---|---|---|
| Driver | My Deliveries → open own trip | Stops and orders listed; buttons only on orders still out for delivery. Do not press them |
| Driver | Type `https://sadms.shop/orders` in the address bar | "Access denied" page |
| Sales Executive | Order History → one own **Dispatched / Out for Delivery** order | **No Cancel** and no status buttons |
| Sales Executive | Order History → one own **Pending** order (if one exists) | Only **Cancel** (do not press) |
| Sales Executive | Order History, Payment Summary, Sales Reports | Only own orders |
| Retailer (if an active login exists) | Orders → own order | Own shop only; same Cancel rule |
| Super Admin | Order details of a normal Out for Delivery order | **Delivered** and **Cancel** still offered (P18 does not change office cancellation) |
| Super Admin | An order with an item-by-item partial delivery (if one ever exists) | No **Delivered** button |

Company/tenant separation cannot be checked on production (it has one company). It is covered by the isolated tests.

---

## 7. Client decision sheet

| # | Decision | Options | Blocks P18 deployment? |
|---|---|---|---|
| 1 | Driver data access (OBS-1) | Approve: drivers see only their trips in the Driver Portal | **Yes** |
| 2 | Executive/retailer cancellation (OBS-10) | Approve: only Pending, Approved or Packed orders without an invoice; otherwise the office handles it | **Yes** |
| 3 | Manual Delivered after partial delivery (OBS-2) | Approve: blocked; finish through Delivery Reconciliation | **Yes** |
| 4 | Office cancellation after dispatch/invoice (P19) | (a) block for everyone (P19) · (b) keep as today · (c) request an override design | No |
| 5 | Closed shortfall: status (D1) + incentive basis (D4) | D1 keep / auto-Delivered; D4 I1 ordered · I2 delivered · I3 exclude | No |
| 6 | Credit note on closure (D2) and report basis (D3) | Manual (today) / required; ordered (today) / net | No |
| 7 | Driver documents for own trips | None (today) / challan only / challan + invoice; prices visible? | No |
| 8 | 168 cancelled orders with issued invoices | With the accountant (restricted report) | No |

**P18 can be deployed on its own** once decisions 1–3 are approved. It needs none of the deferred items (P19, closed-shortfall completion, driver documents, reconciliation), and none of them needs P18 to be rolled back later. If decision 1–3 is rejected or modified, P18 must be adjusted and re-tested before deployment.

---

## 8. Test evidence (P18)

| Run | Environment | Result |
|---|---|---|
| New `test_handover_safeguards.php` | Local PHP 8.5 / MySQL 9 | 108/108 |
| Same on unpatched production baseline (negative control) | Local | 51 failures, all on the three findings |
| Full backend suite, reconciled | Local | **75/75 files, 1,525 assertions, 0 failing** — 73 files passed in the full run (1,478 assertions); the 2 files whose old expectations were corrected were re-run: 14/14, 33/33. No file was skipped by the runner |
| Six-step swap, each intermediate state | Local | 7 states, no HTTP 500, no fatal error; wrong order → 6 × HTTP 500 |
| Affected backend files (72 of 75; 3 unrelated: company logo, phone validation, stock movement types) | **Docker PHP 8.2.33 + MariaDB 11.8.9** (ARM build; production is x86) | **72/72 files, 1,487 assertions, 0 failing** (`P18…/evidence/rehearsal_php82_mariadb118.txt`) |
| Frontend | Local | 72 files, 878/878; `tsc` clean |
| Post-deploy check script | Local, synthetic | 23/23 |
| Production deployment | Server, 2026-09-29 | Preflight 6/6 = originals; backup `pre_p18_20260929_132013Z`; swap 13:20:41–13:20:59Z, each hash verified; lint 79/79; unauthenticated 401 JSON; error log quiet (13:21Z, 14:49Z) |
| Authenticated production checks | Owner, Mac Terminal | **23 passed, 0 failed** (Driver + Super Admin). Sales Executive / Retailer: **pending** |
