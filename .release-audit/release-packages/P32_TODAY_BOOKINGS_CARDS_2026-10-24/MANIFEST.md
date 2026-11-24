# P32 — Admin dashboard: "Today's Bookings" + "Today's Booking Amount" (salesperson bookings)

**Status: PACKAGED, NOT DEPLOYED. Requires the owner's exact approval (§A). Requires the deployed P28d + P29 + P29a + P29b
and nothing newer (§1).** Owner request 2026-10-24: two clickable dashboard cards after the existing eight — orders booked
today by sales personnel (all salespeople, all statuses) and their combined saved order value — opening the Orders list on
the same rule with full-list totals. Revised the same day by the owner: **only orders booked by sales personnel**; admin- and
retailer-created orders excluded; bookings of salespeople later deactivated or deleted kept. coupgrade.com and the CRM are
out of scope.

## 1. Required baseline — the deployed P28d + P29 + P29a + P29b (and nothing else)

Confirmed 2026-10-24 from `release-packages/DEPLOYMENT_LOG.md` (last entry P29b, 2026-10-23 11:37Z) and by the P28d, P29,
P29b/P30 and P31 sessions (no deployment since; P30 and P31 not deployed). Re-checked freshly on the server by tool 1.

| Item | Required live value |
|---|---|
| `src/` | the 104 PHP files of `P29B_MOBILE_SUBMISSION_SAFETY_2026-10-23/backend/EXPECTED_SRC_AFTER_P29B.sha256` (here `backend/EXPECTED_PRODUCTION_SRC.sha256`) |
| `src/Support/Clock.php` | `6d1fb9ab086e8c23b213788c473b1c4931d1945d10d7a495b7d2804e50069710` (replaced) |
| `src/Http/Controllers/OrderController.php` | P29b `ab0ed36120107db048f128affcec90b7d681b91a7d4b25302d8a2dc7dd94fe4b` (replaced) |
| `src/Http/Controllers/DashboardController.php` | P24 `174bc0fa1e3838e8787f5b9eb4947cc70fafe28dbd5271253b2dd19eae362fe9` (replaced) |
| `src/routes.php` | `05dd55a220d8fd9131d2c8bc98a00de50bc014cfdca79be9be86c3c1f9f18b81` — **NOT changed by P32** |
| `public_html/index.html` | P29b `f6589dbab14dca19dd9a52bf73e7ccfbabb640946507c5bdd43db2fcc95dc57d` — so P30, P31 or any other frontend is not live |
| `public_html/index.php` | P25 `52bb17d4…` (not touched) |
| Release backups | none newer than P29b's `pre_p29b_20261023_113658Z` (no later deployment) |
| Database | migration ledger 34 (M15); P32 adds **no** migration and never writes |

`tools/1_preflight_readonly.sh` checks all of this freshly and stops otherwise (then: no backup, no rollback). It also prints,
read-only, how the last 30 days' orders were created (source × creator role) and how many salesperson bookings belong to
salespeople now suspended or deleted — the production facts behind §3 — and checks `fk_orders_placedby` is ON DELETE RESTRICT.

**Stop gate (owner, 2026-10-24).** If ANY order (any date, not deleted) has a source and a creator role that disagree —
marked SALES_EXECUTIVE but not created by a sales-executive user of the same company, or created by a sales-executive user but
marked ADMIN / RETAILER_DIRECT — P32 would leave it out of the cards and the list, so the preflight **FAILS and lists them**
(company, order number, IST booking time, status, source, creator role; 25 most recent) for the owner's review. It does not
continue on a warning. It passes only when there are none, or when re-run after review with
`P32_MISMATCH_ACKNOWLEDGED=<exact count>` (any other number still fails). A count that changes after review fails again.

## 2. Contents (only these change)

| Part | What | sha256 |
|---|---|---|
| `src/Support/Clock.php` | **+14 lines, none removed**: `businessDayRangeUtc(date)` — an IST business date as the half-open UTC range [00:00 IST, next 00:00 IST) | `0711f9140ddff6705bd2076ea942ef4e7ca7415b3c01b7b07f04c74a6f9c9b97` |
| `src/Http/Controllers/OrderController.php` | **+54 / −4**: `SALESPERSON_BOOKING_SQL` (the rule, §3); `GET /orders` gains `bookedOn=YYYY-MM-DD` (IST day) and `bookedBy=SALES_EXECUTIVE` (anything else → 422); `meta.totalAmount` = SUM(total_amount) of **every** matching order beside `meta.total` (one query; additive); list rows now carry the creator's name (`placedBy.name`, previously "Unknown" in lists — the order page already showed it). Existing filters, role scope and sorting unchanged | `36ef2dc0d923088639d2b9fc492f64251427eac249857ae32fc9688dfedf9306` |
| `src/Http/Controllers/DashboardController.php` | **+27 lines, none removed**: `todayBookings {date, orders, value}` in `GET /dashboard/summary`, **Super Admin only** (null for every other role). Every existing figure unchanged | `52dcc7597fb27dec7547631567dcdedd2cb49e045a2f9a26adae538edf14336c` |
| Frontend | build **`index.html` 781610b61b13cc4dfe7e5b34474999e283eee986853dd9e8d1996c499de598ff**, 84 files, see `frontend/NEW_ASSETS.txt`, 0 clashes; only `DashboardPage.tsx` and `OrdersPage.tsx` changed (`frontend/src_patches/`) | `frontend/UPLOAD_FILES.sha256` |
| `routes.php`, migration, dependency, data | **none** | — |

Screens: two cards in a third row after the existing eight and before the charts, same StatCard (typography, border, icon,
hover); 4 / 2 / 1 columns on desktop / tablet / phone. "Today's Bookings" — count, "All sales personnel · All statuses";
"Today's Booking Amount" — ₹ Indian grouping (₹1,25,450.00), "Total booking value · All statuses". 0 and ₹0.00 when there are
none; skeleton while loading; "Couldn't load bookings. Refresh to try again." (no link, no zero) if the summary fails. Both
cards open `/orders?bookedOn=<IST date from the server>&bookedBy=SALES_EXECUTIVE`: no status or salesperson filter; a banner
with the booking date, scope, and the server's full-list count and amount (never just the page), Clear; each row shows order
number, booking date and time (IST), retailer, the salesperson **who booked it**, status and order value. Order dates in the
Orders list are now read as UTC and shown in IST (before, 00:00–05:30 IST orders showed the previous day's date).

## 3. The rule (identical in both cards, the list and its totals)

* **Booked by a salesperson** = `orders.source = 'SALES_EXECUTIVE'` **and** the creator `orders.placed_by_user_id` is a
  user with `role = 'SALES_EXECUTIVE'` in the same company. Both are written once by `OrderService::create()` from the signed-in
  user (source from the creator's role; placed_by = the creator) and never changed by the application.
  * Both are required: `orders.source` has the database default `'SALES_EXECUTIVE'`, so a row written without it is no proof.
  * `orders.sales_executive_id` is **not** used: it is the shop's assigned executive and is also set on admin-created orders
    (and may later be changed or cleared).
  * Salespeople later deactivated or deleted keep their bookings. **"Deleted" means the application's own deletion, which is
    the only one it offers** (Sales Executives → delete = `DELETE /sales-executives/{id}`, SalesExecutiveController::destroy):
    a SOFT delete — the sales-executive profile gets `deleted_at`, `is_active = 0` and a renamed employee code; the login
    gets `deleted_at` and status SUSPENDED; both rows stay, the role stays SALES_EXECUTIVE. Deactivation (`PATCH …
    isActive=false`) sets `is_active = 0` and suspends the login. P32 tests no status / is_active / deleted_at, so both keep
    every booking (tested through these real endpoints, PHP 8.5 and 8.2, and in the rehearsal). Nothing in the application
    hard-deletes users or sales executives; a hard delete outside it (manual SQL) of a login that created orders is refused by
    the database (`fk_orders_placedby` ON DELETE RESTRICT, error 1451 — tested; tool 1 checks the rule on production).
    `users.role` is set only when an account is created.
  * Excluded: orders created by a Super Admin (source ADMIN) or by a retailer login (source RETAILER_DIRECT).
* **Today** = `orders.order_date` (the creation instant, `DATETIME(3) DEFAULT CURRENT_TIMESTAMP(3)`, UTC, never rewritten) within
  00:00 IST → next 00:00 IST, converted to UTC. Not approval, dispatch, delivery, invoice or update dates.
* **All statuses** (pending … delivered, cancelled, rejected); soft-deleted orders (`deleted_at`) excluded; caller's company only.
* **Amount** = `SUM(orders.total_amount)` — the saved grand total shown on the order (taxable + GST + cess + round-off after
  discount); not recomputed from prices, not invoice or payment totals; each order once (no item/invoice/payment join).
* Super Admin only for the cards (there is no separate Admin role); the list keeps its existing role scope.

## 4. Install compatibility (rehearsed)

Clock first, then OrderController, then DashboardController, then the frontend. Every intermediate state works: P29b
controllers + P32 Clock (a method added); P32 OrderController + P29b dashboard; P32 backend + P29b page (the page ignores
`todayBookings` and `meta.totalAmount`, and sends no `bookedOn`/`bookedBy`). `routes.php` never changes.

## 5. Deployment (owner approval §A first) — on the server, from the staged package

```
cd ~/release_staging/P32_TODAY_BOOKINGS_CARDS_2026-10-24
bash tools/1_preflight_readonly.sh                 # PREFLIGHT: ALL PASS — fresh, read-only. FAIL → stop (no backup, no rollback)
                                                   #   mismatches listed → owner reviews; only then, if the owner decides
                                                   #   to proceed:  P32_MISMATCH_ACKNOWLEDGED=<n> bash tools/1_preflight_readonly.sh
BK=$(bash tools/2_backup_before_release.sh)        # verified backup (BACKUP_SHA256SUMS) — prints the backup dir
bash tools/3_install_backend.sh                    # Clock, OrderController, DashboardController; routes.php unchanged; 4 routes
                                                   #   401 in 5 consecutive rounds (≤ 180 s) + read-only functional check (else exit 6)
bash tools/4_install_frontend.sh                   # new assets, index.html last (refuses unless live index is P29b's)
bash tools/5_post_deploy_server_check.sh "$BK"     # SERVER CHECK: ALL PASS — run once, never re-run to obtain a pass
```

Upload: `COPYFILE_DISABLE=1 tar | ssh sadms-hostinger` (umask 077), compare the archive sha256, `sha256sum -c SHA256SUMS`.
All-clear from the other sessions (P28d, P29, P29b/P30, P31) before any ssh. Every installed file mode 644 (set by the tools).
Steps 3 and 5 run the **installed** DashboardController::summary() and OrderController::index(?bookedOn=today&bookedBy=
SALES_EXECUTIVE) server-side for every company as a Super Admin, inside a READ ONLY transaction (`tools/p32_check.php`), and
require Today's Bookings, Today's Booking Amount, list total and list amount = an independent SQL statement of §3 — signed-out
HTTP checks alone cannot see code behind sign-in. Then the owner's signed-in checks: `POST_DEPLOY_CHECKLIST.md`.

## 6. Rollback — `tools/9_rollback.sh <backup dir>` → exactly the deployed P29b

* **Preflight fails → STOP**: nothing changed; no backup, no rollback.
* **A step fails after changes began →** `bash tools/9_rollback.sh "$BK" --check` (read-only), then `bash tools/9_rollback.sh "$BK"`
  only if the check passes. The guard refuses (exit 7, nothing changed) if a release backup newer than this one exists, a live
  `src/` file is neither the P29b nor the P32 version, a P29b file is missing, `routes.php` is not 05dd55a2, or the live
  `index.html` is neither P29b's nor P32's. Never force a refused rollback. A partial P32 install is accepted.
* The rollback restores P29b `index.html` first (so no P32 page ever talks to the P29b backend), then DashboardController,
  OrderController, Clock; requires `src/` = the 104 P29b files; waits for the routes to answer 401 in 3 consecutive rounds. It
  then **moves its backup** to `~/sadms_release_backups/rolled_back/` (kept intact) so P29b's own guarded rollback is not
  blocked by a rolled-back P32. No data to undo (P32 never writes); new assets stay, unreferenced.
* **Order once P32 is live: P32 → P29b → P29a → P29 → P28d.** P29b's rollback refuses while P32's backup is the newest
  (rehearsed: refused with P32 live, allowed after P32's rollback).

## 7. Other releases (no change lost)

**Owner decision 2026-10-24: P32 first, then P30 rebuilt on P32's tree. P30 and P31 stay undeployed while P32 is reviewed**
— confirmed by the P30 session (codex-crm-81: no packaging for deploy, ssh or deploy until P32 is live or withdrawn; it is
confirming the order with its owner directly) and the P31 session (codex-crm-cc: local only, rebase on P32 afterwards). The
P28d and P29 sessions have nothing planned. All-clear from each session before any ssh.

* **P30** (Hindi/Marathi, frontend only, packaged, not deployed; changes DashboardPage.tsx, not OrdersPage.tsx) and **P31**
  (New Order footer, local only; changes NewOrderPage.tsx) both build on P29b. Whichever deploys after another must be rebuilt
  on it: P32's tools 1/2/4 refuse unless the live index.html is P29b's, and P30's preflight refuses unless it is P29b's —
  neither can silently overwrite the other. P32's two frontend patches apply cleanly to the P30 and P31 trees; P30 + P32 merged
  (scratch) passes `tsc` and vitest 1078/1078. P32's cards are Super Admin only → no Hindi/Marathi keys needed.
* Orders list From/To still compares UTC with IST dates (`ISSUE_ORDER_DATE_FILTER_TIMEZONE_2026-10-23.md`) — unchanged;
  `bookedOn` is separate and correct.

## 8. Verification (evidence in `evidence/`)

See `evidence/TEST_RESULTS.md` (all runs, what was not run) and `evidence/rehearsal_P32.log`.

## 9. Attempt 1 (2026-10-24 03:11–03:12Z) and revision 2

Attempt 1 (owner-approved): preflight ALL PASS (0 source/creator mismatches), backup verified, the 3 backend files installed —
but step 3's read-only functional check did not run: `tools/_p32.sh` (attempt-1 sha256 69aaceb9c064d013…) read the company
list through bash process substitution `< <(…)`, which needs `/dev/fd`, absent on the host ("/dev/fd/63: No such file or
directory"); the loop ran zero times and the tool printed "verified". Treated as a step failure → `9_rollback.sh --check`
allowed → rollback at 03:12:14Z; production = P29b (verified; P29b's own server check ALL PASS). Frontend never installed.
Records: `DEPLOYMENT_LOG.md`, `../P32_server_steps_2026-10-24.log`.

Revision 2 changes only `tools/_p32.sh` (`code_check`: company list via a temp file; **fails closed** — at least one company,
exactly 5 PASS lines per company, no FAIL, every exit code 0) and the rehearsal (now runs with `/dev/fd` removed, as on the
host; reproduces the attempt-1 failure with the old helper and shows the fixed one fail closed). Application files, frontend
build, other tools and the rule are unchanged. No other tool uses process substitution.

## A. Approval wording (the owner copies this exactly to authorise production)

> **I approve deployment of P32_TODAY_BOOKINGS_CARDS_2026-10-24 revision 2 (after attempt 1 was rolled back; tools/_p32.sh sha256 1a0e0978e0b53ebd5ee34dc7514d72d8abe026715a1d13a470f68df09e1319f6) to sadms.shop on top of the deployed P28d + P29 + P29a + P29b state (src/ 104 files with routes.php 05dd55a220d8fd9131d2c8bc98a00de50bc014cfdca79be9be86c3c1f9f18b81, ledger 34, frontend index.html f6589dbab14dca19dd9a52bf73e7ccfbabb640946507c5bdd43db2fcc95dc57d, and no later deployment), consisting of: the backend files (sha256, in this order) src/Support/Clock.php 0711f9140ddff6705bd2076ea942ef4e7ca7415b3c01b7b07f04c74a6f9c9b97 (replacing 6d1fb9ab086e8c23b213788c473b1c4931d1945d10d7a495b7d2804e50069710); src/Http/Controllers/OrderController.php 36ef2dc0d923088639d2b9fc492f64251427eac249857ae32fc9688dfedf9306 (replacing ab0ed36120107db048f128affcec90b7d681b91a7d4b25302d8a2dc7dd94fe4b); src/Http/Controllers/DashboardController.php 52dcc7597fb27dec7547631567dcdedd2cb49e045a2f9a26adae538edf14336c (replacing 174bc0fa1e3838e8787f5b9eb4947cc70fafe28dbd5271253b2dd19eae362fe9); with routes.php unchanged; and the frontend build index.html sha256 781610b61b13cc4dfe7e5b34474999e283eee986853dd9e8d1996c499de598ff — two Super Admin dashboard cards, "Today's Bookings" and "Today's Booking Amount", counting orders booked today (Asia/Kolkata, by order_date) by sales personnel only (source SALES_EXECUTIVE and created by a sales-executive user, including salespeople later deactivated or deleted through the application, whose deletion is a soft delete that keeps the profile and login rows — the application has no hard delete, and the database refuses one for a login that created orders; admin- and retailer-created orders excluded), in every status, at their saved order total, both opening the Orders list on the same rule with totals over the full list, with no migration, no new dependency and no change to existing dashboard figures, order data, stock, invoices, payments, credit notes, returns, CA/Tally exports, P28d or P29/P29a/P29b behaviour. Step 1 must confirm, read-only and fresh, the deployed P28d + P29 + P29a + P29b state; if it fails, stop without backup or rollback. If step 1 lists any order whose source and creator role disagree, stop and report them to me for review; continue only with a new instruction from me naming the exact acknowledged count. Step 2 must complete and verify the backup; every installed file must be mode 644; step 3's and step 5's read-only functional checks must pass; step 5 must pass in full on its single run. If a step fails after changes began, run tools/9_rollback.sh --check first and roll back only if it passes; never force a refused rollback. Do not change coupgrade.com or the CRM.**
