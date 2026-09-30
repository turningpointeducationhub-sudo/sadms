# SADMS — Final completion assessment (2026-09-28; updated after P16 deployment 08:15:57Z)

> **INTERNAL — do not publish.** Contains production findings, retailer and staff data references.

## Verdict: **NOT READY** for final handover

The approved scope is implemented and deployed, and the parts in daily use run correctly on production. Handover is
blocked by four concrete items (§6): (1) tax documents are issued without seller GSTIN/address, which needs your
company details; (2) there is no verified off-server backup or recovery (P15 paused); (3) no authenticated owner
acceptance is recorded for P1–P16; (4) two business decisions decide whether incentive and target screens show
meaningful figures. The authorization defect found today (P16) is **fixed and deployed** (2026-09-28T08:15:57Z).
"READY FOR OWNER ACCEPTANCE" applies once (1)–(2) are closed; the read-only owner checklist (§5) can start now.

**Approved requirements: 52** — evidenced in production **40**, partial **5**, missing **0**, deployed-but-not-evidenced
**7**. Authenticated owner acceptance: **12 rows** confirmed by your own recorded checks (F4 and G2 only in part) —
**none for P1–P16**. *Not* "100% complete".

### Evidence tiers (kept separate throughout)

| Tier | Meaning | Source |
|---|---|---|
| 1. Implemented + tested | code exists; local suites and PHP 8.2/MariaDB rehearsals pass | repository, test logs |
| 2. Deployed | the same code runs on production | file hashes (80/80 identical), `DEPLOYMENT_LOG.md` |
| 3. Evidenced in production | production **data** shows the workflow operating correctly, or a read-only verifier / owner-run QA confirms it | read-only SQL, logs, your QA reports |
| 4. Authenticated acceptance | a person signed in to the live app and confirmed the screen/workflow | **only your own recorded checks** |

**What "verified complete" (now 40) means:** those requirements reached **tier 3** — deployed, and production data or
verifiers show them working (e.g. 139 attendance records with GPS, 368 rate requests, payment status = rule for 1,052
orders). It does **not** mean anyone checked the logged-in screens in this assessment: I used no credentials and
created no accounts. Tier 4 exists only where §2 shows **OA**, and for no release from P1 to P16.

## 1. How the approved scope was established

* **No original requirements document exists** (re-checked: `INITIAL_REQUEST_COMPLIANCE.md` is a session report).
  Scope was reconstructed from: ROADMAP Phases 1–3 ("Done" = the built baseline); **545 distinct owner instructions
  2026-08-27 → 2026-09-27** (every feature below has an "APPROVED…" instruction); your 2026-09-20 seven-block scope;
  business decisions (round-off reversal 09-04, historical documents 09-22, refund register 09-26); `DEPLOYMENT_LOG.md`
  P1–P15. Work before 2026-08-27 has no transcripts: evidence there is ROADMAP, code and production data.
* **Superseded, by documented decision:** whole-rupee round-off → exact decimals + historical backfill (09-04);
  KG incentive rules → bag scheme (08-29), then all rules deleted by the admin (08-31, see G2); "PO" → "Approved Bill"
  (09-03); retailer State/PIN/Landmark fields removed (08-30); Node/Postgres design → PHP/MariaDB (`docs/ARCHITECTURE.md`);
  weekly full uploads archive → incremental encrypted mirror (P15, 09-27).
* **Retailer portal:** approved (ROADMAP Phase 3, read side + API ordering); acceptance pending a retailer login.
* **Not promised (no approval found):** Android/mobile apps, multi-distributor SaaS, ROADMAP Phase 4 (email/SMS,
  retailer self-ordering screen, offers at cart time, image pipeline, object storage, Redis, incentive payout
  close-out / ledger posting, mobile-first capture). Unused schema for these exists (carts, offers, price lists,
  banners, incentive_ledger — all 0 rows).
* **Ambiguous:** the admin **Targets** page — its data job was never scheduled and encodes the retired KG scheme
  (decision pending; nothing changed).

## 2. Requirements-to-evidence table

Status: **V** = verified complete (deployed; workflow observed working on production through real data, a read-only
verifier or owner-run QA; no open gap) · **P** = partial (concrete gap) · **U** = deployed, workflow not yet evidenced
on production · **OA** = owner-confirmed in your own messages. Production = identical source (all 80 backend files
byte-identical local↔production, 2026-09-28) unless noted. "Tests" = local suites (73–74 files, 1,410+ assertions;
frontend 874) plus PHP 8.2/MariaDB rehearsals per release.

| # | Requirement (role) | Implementation / deployment | Tests | Production evidence | Owner | St. | Gap |
|---|---|---|---|---|---|---|---|
| A1 | Login, refresh, single-device sessions, rate limiting (all) | Core/Auth, front controller | auth used by all suites | 24 users; logins daily (admin 09-27, exec 09-26, driver 09-27); 519 attempts logged | — | V | — |
| A2 | First-login password change; 10-digit phone rule (staff) | 09-01 deployments | F-2 tests | enforced (09-01 incidents resolved) | **OA** 09-01 (F-2) | V | — |
| A3 | Role and tenant isolation (all) | route roles + controller checks; **P16 deployed 2026-09-28** | 63 test files use a 2nd tenant; P16 test 7/7 (incl. unauthenticated, cross-tenant) | 1 tenant; no order ever placed by a driver; unauthenticated GET/POST `/orders` → 401 | — | V | authenticated driver refusal not checked on production |
| A4 | Company settings: legal name, GSTIN, address, logo (admin) | P1 (09-24) | company suites | only name/legal name set; state 27 preset | — | **P** | your company details (§4 owner input) |
| A5 | Document history: old documents keep their seller details (admin) | P9 (09-24) | P9 suites | 875 invoices = 875 seller snapshots | — | V | — |
| A6 | Audit trail | Audit | suites | active (last 2026-09-27) | — | V | — |
| A7 | Notifications bell + live updates | routes, SSE `/events` | suites | 3,707 notifications, last 09-26; user-scoped | — | V | — |
| B1 | Products: images, stock add, rate column, bag size (admin) | 08-28…08-31 | suites | 82 products; stock purchases up to 09-27; 0 negative stock | memory: stock feature not client-verified | V | — |
| B2 | Retailers: image + GPS, camera, simplified form, beat, newest first (admin, exec) | 08-28…09-03 | suites | 997 retailers | **OA** 08-30 | V | — |
| B3 | Sales executives: profile photo, reset password, beat ownership (admin) | 08-29…09-01 | suites | 14 active | **OA** 09-01 | V | — |
| B4 | Supporting masters: categories, brands, units, tax, areas, beats (admin) | masters CRUD (admin writes) | suites | 90 beats, 24 categories, 11 tax rates | — | V | — |
| B5 | Vehicles, drivers, godowns (admin) | 5A, 5E | driver/godown suites | 5 vehicles, 2 drivers (1 QA suspended), 1 godown | — | V | — |
| C1 | Attendance punch-in/out with GPS, history (exec, admin) | 08-28, 09-03 | attendance tests | 139 September records, all with GPS | — | V | 72 of 139 left incomplete (no punch-out) — practice |
| C2 | Attendance auto-finalization (daily 18:45 UTC) | `bin/finalize-attendance.php` (production-only until today) | — | runs daily; 09-27: "Finalized 6 of 6" | — | V | source now synced to the repository |
| C3 | Executive self-target KG/L at punch-in | 08-28 | — | 19 records carry a self-target | — | V | — |
| C4 | Weekly beats per executive and weekday; today's beat; beat lock | 08-28 | beat tests | 103 weekday assignments | — | V | — |
| C5 | Same-day beat change request + reason, admin approval | 08-31 | tests | 2 requests (last 09-04) | — | V | — |
| C6 | Executive mobile dashboard, home navigation, menu labels | 08-31 | UI tests | in daily use | **OA** 08-31 | V | — |
| D1 | New Order: search (incl. Marathi), quantity input, bag/pieces display, mobile | 08-28…08-31 | UI tests | 274 orders in the last 7 days | **OA** 08-31 (×2) | V | — |
| D2 | Order lifecycle state machine; admin transitions; salesperson filter | baseline + 09-03 | suites | 1,052 orders; transitions enforced | — | V | **practice:** 652 orders sit at OUT FOR DELIVERY, 14 DELIVERED (§3.8) |
| D3 | Order-specific rate approval (exec requests, admin decides) | 09-04 | suites | 368 requests (334 approved, 29 pending); no duplicate pending | **OA** 09-04 (steps 5–7) | V | — |
| D4 | Exact-decimal order values (round-off reversed, history backfilled) | 09-04 | suites | 0 orders whose total ≠ lines; 35 invoices of 09-01…09-04 differ by ≤ ₹0.50 (accepted billing basis) | — | V | — |
| D5 | Stock moves on dispatch; returns on post-dispatch cancel; cancellation guard | baseline + 09-22 cancellation guard | stock/concurrency suites | 0 negative stock; 6 *deleted* products differ from their last movement (approved 08-31 cleanup) | — | V | — |
| D6 | Credit limit / retailer exposure from real orders | P3/P8 | exposure suites | verifier: exposure ₹29,300.16; all credit limits 0 (gate dormant) | — | V | — |
| D7 | Documents: Approved Bill, challan, tax invoice, A5 layout, Devanagari, salesperson | 08-28…09-01 | document suites | 875 invoices, numbers 38–912 contiguous (1–37 removed in approved cleanup) | **OA** 09-04 (bill PDF) | **P** | seller GSTIN/address missing (A4) |
| E1 | Sales reports + CSV/Excel export | baseline + 08-31 | report tests | in use | **OA** 08-31 | V | — |
| E2 | Order summary / analytics | 09-04 | tests | route live; no production use evidenced | — | U | owner check |
| E3 | Detailed order Excel export | 09-04 | tests | used in the ₹4 reconciliation (09-04) | — | V | — |
| E4 | Vehicle Plan Summary, Excel, client report | 09-12, P10, 09-24 fixes | VPS suites | live (`86d40235…`) | your Excel checks after the 09-24 fixes pending | U | owner check |
| F1 | Payments: add, reverse, idempotency, overpayment guard | 09-05 | payment suites | owner-run QA on a QA order 09-05; now 0 active payments (4 reversed) | **OA** 09-05 (QA run) | V | not in live use yet |
| F2 | Payment/Collection Summary | 09-06, P12 | report tests | verifier: collectible ₹21,97,350.09 | — | V | — |
| F3 | Payment status consistency | P12 | refund/payment suites | stored = rule for 1,052 / 1,052 orders (2026-09-28) | — | V | — |
| F4 | Credit notes (issue, PDF, history) | 7G1–7G4 | credit-note suites | 0 issued | 7G4 UI **OA** 09-20 | U | genuine event |
| F5 | Refund register | P11 | refund suites | 0 refunds | — | U | genuine event |
| G1 | Bag configuration + bag snapshot on order lines | 08-28 | bag tests | 2,059 of 2,412 recent lines carry bag data; 45 of 58 active products configured | — | V | 13 active products have no bag size |
| G2 | Incentives: bag metric, daily/monthly schemes, progress UI | 08-29 | incentive tests | **all 3 rules deleted by the admin 2026-08-31 12:08** → no scheme; engine counts DELIVERED orders only | dashboard heading **OA** 08-31 | **P** | decisions §4 |
| G3 | Targets panel (admin, exec) | baseline + `bin/ensure-targets.php` | — | target rows only for Aug 2026; daily job never scheduled; encodes the retired KG scheme | — | **P** | decision §4 |
| H1 | Vehicle plans: create, capacity, plan, dispatch (stock + invoice) | Phases 1–4 | plan suites | 13 plans | **OA** 09-06 (Phase 3 UI QA) | V | — |
| H2 | Driver portal, driver accounts, password reset | 5A–5D | driver suites | controlled production QA 09-06/07 | — | V | — |
| H3 | Stops, GPS snapshots, route map, sequencing, nearby suggestion, godown | 5B–5F | stop/godown suites | 14 stops | — | V | intermittent test failure noted (§3.9) |
| H4 | Delivery execution: arrive, deliver, fail, skip; admin progress; trip completion | 6A–6D | 6a–6d suites | 10 events, 1 completed plan | — | V | — |
| H5 | Proof of delivery: private storage, photo, signature, admin review, backup | 6E1–6E4 | 6e suites | 4 evidence files; genuine QA on SO/2026-27/00165 (09-09) | — | V | — |
| H6 | Partial (item-level) delivery | 7A–7D | 7c suites | 0 item-level deliveries recorded | — | U | genuine event |
| H7 | Close remaining / receive return / release for re-planning | P4/P5/P6 | P4–P6 suites | enabled; 0 closures, returns, releases | — | U | genuine event |
| H8 | True order of same-millisecond delivery attempts | P14 | 9/9 + negative control | read-only: 14/14 read paths | — | V | — |
| H9 | Order Detail fits phone screens | P13 | browser 360/390/414 px | live index `b84fd560…` | — | U | your phone check |
| I1 | Daily database + delivery-proof backup (21:30 UTC) | `backup_pod.sh` | — | 17 consecutive SUCCESS sets | — | V | — |
| I2 | Off-server copy, alerts, retention, restore test | P15 (tooling installed 09-27) | 46 + 10 + 12 tests | Google Drive **not connected**; deletion disabled | — | **P** | §4 operations |
| I3 | Migration ledger | P7 (09-24) + later rows | — | `schema_migrations` 27 rows | — | V | — |
| I4 | Operational documentation of the real system | 09-21 docs rewrite, packages | — | — | — | V | ROADMAP/README still describe the Node era |
| I5 | Source of truth = production | today | — | 80/80 backend files identical; 3 production-only files synced today | — | V | — |
| I6 | www → apex redirect, CORS | 09-01 | — | live | — | V | — |

## 3. Architecture findings (evidence → practical impact)

1. **Authorization defect (fixed and DEPLOYED as P16, 2026-09-28T08:15:57Z).** `POST /orders` is open to every role; the controller had no DRIVER
   rule, so a driver login could create orders for any shop, credited to another executive. Reproduced over HTTP;
   the pre-fix controller fails the new test (only G1); the fix passes 7/7 locally and on PHP 8.2/MariaDB, adding one
   7-line block and removing nothing. Production exposure was latent: no order was ever placed by a driver. **Impact:** misattributed sales/incentives if a driver account were
   misused. All other write routes: admin-only (45), driver-only (6), exec/admin (5), exec (4); public = login/refresh/
   logout only; the other `'*'` routes are own-account actions or role-checked (status changes: driver has no
   permitted transition).
2. **Contracts.** All 73 distinct API paths the frontend calls exist in the route table (two use dynamic action segments,
   checked by hand).
3. **Source of truth.** All 80 backend files are byte-identical on production and locally. `bin/finalize-attendance.php`
   (scheduled), `bin/ensure-targets.php` and the front controller `public_html/index.php` existed **only on production**.
   Copied into the repository today (hashes `9f1747ff…`, `a46af77a…`, `37231880…`; no secrets). **Impact:** a rebuild
   from the repository previously could not have reproduced the scheduled attendance job.
4. **Database constraints.** 172 foreign keys; uniqueness enforced for one invoice per order, invoice and order numbers,
   one attendance per executive per day, one active plan per order, weekday beats, and idempotency keys for payments,
   refunds, credit notes, closures, returns and delivery events. No duplicate pending rate requests.
5. **Financial consistency.** Stored payment status = canonical rule for all 1,052 orders; order totals = sum of lines
   for every order; invoice/order differences only on 35 invoices of 09-01…09-04 (≤ ₹0.50, the accepted billing basis);
   collectible and exposure totals unchanged since P11.
6. **Stock consistency.** No negative stock; the 6 mismatches are soft-deleted products whose sale movements the
   approved 08-31 cleanup removed — no live impact.
7. **Documents.** Invoices immutable; seller snapshot for every invoice (875/875). **But every document still carries
   no seller GSTIN/address** — a tax-invoice content gap until your company details are entered.
8. **Operations — order completion practice.** 651 of 652 OUT FOR DELIVERY orders were never on a vehicle plan and
   were set by the admin by hand; only 14 orders were ever DELIVERED. The app allows the admin to complete them.
   **Impact:** the incentive engine counts **only DELIVERED** orders, and retailer exposure and "delivered" figures read
   low. The planned-trip and driver delivery workflow is rarely used (13 plans, last 09-19).
9. **Tests.** Frontend 874/874, `tsc` clean. Backend with P16: two logged sequential sweeps **74/74 files, 1,418
   assertions each**. One earlier run had a single failing check in `test_vehicle_plan_stops.php` that has **not
   recurred** (2 full sweeps + 13 isolated runs); its assertion was not captured, so its cause is **unidentified** —
   an open watch item, not confirmed unrelated. The test runner now prints failing assertions.
10. **Scheduled jobs.** 21:30 backup and 18:45 attendance finalization run (logs current). No targets job (see G3).
11. **Recovery.** Daily on-server backups verified; release dumps restore-verified at each release. No off-server copy,
    no failure alerts. `sadms.shop` has **no MX/SPF**, so any server e-mail is best-effort; Healthchecks.io is the planned
    alert path.
12. **Attendance practice.** 52% of September attendance days were auto-closed as incomplete (no punch-out).

## 4. Remaining tasks

**Code:** none open. A small follow-up only if you decide to retire the Targets page.

**Deployment:** none pending (P16 deployed 2026-09-28T08:15:57Z).

**Owner input / decisions:**
1. Company details: GSTIN, PAN, registered address, city, PIN, confirm state 27, contact e-mail/phone, logo.
2. Targets page: retire it, or define bag-based targets (then schedule a daily job).
3. Incentives: configure the scheme you want paid (none is active since 08-31), and decide how DELIVERED is recorded —
   mark orders delivered (manually or by trips), or change the incentive basis (a code change).
4. Seven legacy balances: (a) real due with amount + date / (b) not owed / (c) unknown — no write is proposed.
5. Retailer portal: it **stays in the approved scope** (ROADMAP Phase 3). Its acceptance needs an active retailer login,
   which only you can provide (the one existing retailer user is suspended); until then its checks stay *pending*.
6. Complete 13 active products' bag sizes (they don't count toward bag incentives).

**Operations:** P15 — create your own Google sign-in client, run the guided connect command, first off-server
backup + Mac restore + photo checksum and version-recovery tests, identified test alert, add the four hPanel cron
lines, then review the retention dry run before enabling deletion. Optional: SPF/MX for `sadms.shop`.

**Acceptance:** the read-only checklist (§5); genuine transactions T1–T6 as real events occur; P13 phone check; P14
history check; Vehicle Plan Summary Excel after the 09-24 fixes.

### Held until a documented decision (nothing done without it)
* Incentives and targets stay **pending your business decision**. Not done: bulk-marking historical orders DELIVERED;
  reactivating or scheduling the retired KG target job; creating, altering or reactivating incentive rules.
* Documents: historical seller snapshots are never rewritten.
* Backups: P15 stays **paused**; deletion stays **disabled**.

## 5. Owner checklist (read-only, short — full version in `OWNER_QA_AND_HANDOFF_2026-09-27.md` Part 1)

* **SUPER_ADMIN:** Orders — status matches each order's own figures · Order detail — cards load, balance = outstanding ·
  Payment Summary — five filters · Vehicle Plan Summary Excel + client report · delivery history latest attempt ·
  old invoice unchanged · Company Settings shows "missing seller details" · phone: no sideways scroll.
* **DRIVER:** My Deliveries — own plans; buttons only for orders still out for delivery on a dispatched plan; phone layout.
* **SALES:** own orders only, no admin controls; Payment Summary own orders; My Beat Today; phone layout.
* **RETAILER:** in scope; needs an active retailer login from you (§4.5); own data only, no payment/credit controls.
* Anything not available yet → "Awaiting genuine eligible transaction". Never create test transactions.

## 6. Exact blockers to final handover

1. **Seller GSTIN/address absent on tax documents** — requires your company details.
2. **No verified off-server backup and recovery** — P15 paused at the Google connection; deletion disabled.
3. **No authenticated owner acceptance recorded for P1–P16** — checklist §5 not yet done.
4. **Incentives/targets decisions** — without them the Incentives and Targets screens show nothing meaningful.

Not blocking handover (tracked): seven legacy balances; genuine-transaction acceptance (T1–T6) if you choose to accept
those later; attendance punch-out practice; ROADMAP/README cleanup.

## 7. What was verified, and what could not be

**Verified today:** P16 deployment (hash, lint, backup, unauthenticated 401, unchanged routes/frontend); source parity (80/80 files, 3 production-only files synced); route and role table; frontend↔backend
paths (73/73); production constraints, payment status (1,052/1,052), order totals, stock, invoice numbering and
snapshots, module usage — all by read-only queries; the order-placement defect (reproduced, fixed, negative control);
frontend 874/874 + `tsc`; backend sweeps as stated.

**Could not verify:** any authenticated screen (no credentials used, none created); business workflows never exercised
in production (item-level delivery, closure, return, re-planning, credit note, refund); real-phone layout; Google Drive
connection, off-server restore and alert delivery; the hosting plan's disk/CPU limits (hPanel only); requirements
from before 2026-08-27 beyond ROADMAP, code and data (no transcripts exist).
