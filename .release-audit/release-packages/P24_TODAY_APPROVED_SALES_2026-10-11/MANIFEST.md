# P24 — Dashboard date boundaries in IST: "Today's Approved Sales", month-scoped dashboard widgets, retailer home

**Status: DEPLOYED 2026-10-11 19:56 UTC (2026-10-12 01:26 IST), owner-approved; see `DEPLOYMENT_LOG.md` and `POST_DEPLOY_CHECKLIST.md`.** Prepared 2026-10-11 (IST). The content below is the reviewed package, unchanged. Scope: **sadms.shop only.** coupgrade.com and the separate CRM project are not touched.

One combined candidate:
- **One backend file:** `DashboardController.php` ab02c1eb… → **174bc0fa…**.
- **One frontend build:** `index.html` cd58d40b… → **77d24c99…**.
- No migration, no route change, no data change.

All backend work after the daily review left the frontend build unchanged.

## 0. What was and was not read from production

**Nothing in production was accessed while preparing this package**: no SSH session, no web request to sadms.shop, no server file read, no database connection, no business data.

- "Matches production" means the local work trees match the **checksum lists recorded at the 2026-10-07 P22+P23 deployment** (`P22_P23_COMBINED_RELEASE_2026-10-08/backend/EXPECTED_PRODUCTION_SRC.sha256`, `DEPLOY_FILES.sha256`, `frontend/UPLOAD_FILES.sha256`).
- "The production DB connection is UTC" is the recorded result of the **2026-10-04 read-only preflight** (CA-export package).
- Before deployment, `tools/1_preflight_readonly.sh` re-checks this **on the live server**: file hashes, schema metadata and one connection-time-zone query; no business rows.

Built in `.release-audit/work/P24_today_approved_sales/tree` from backend `work/P22_assistant/tree/apps/api-php` and frontend `work/P22_assistant/combined_with_P23/tree` (rebuilds byte-for-byte to the live cd58d40b…). The main `~/Downloads/sfa-oms` tree (not a Git repository; older than production) was **not modified**.

## 1. Root causes

All come from comparing **UTC-stored timestamps** (`order_date`, `approved_at`) with **IST calendar dates**, which puts every boundary at 05:30 IST.

| # | Where | Cause | Effect |
|---|---|---|---|
| D1 | Executive "Today's sales" (+ admin card) | `DATE(o.order_date) = <IST date>` | 00:00–05:30 IST orders missing; after midnight the card read **0 · 0 · ₹0** (the report) |
| D2 | Executive card | counted every order carrying the executive's id (admin-/shop-placed, pending, rejected, cancelled); "billed" meant approved | wrong count and label |
| D3 | Refresh | live stream stops after 20 s (unchanged; §9) | no immediate update after approval |
| M1 | Monthly Sale, hero, Approved Bills | `>= 'YYYY-MM-01'` on UTC columns | 00:00–05:30 IST on the 1st counted in the **previous** month |
| M2 | MoM % on both cards | `Clock::monthStart('-1 month')` overflow on the 31st (after a 30-day month) and 29–31 March | MoM compared the month with **itself** |
| M3 | Sales trend | UTC `CURDATE()` window, UTC-day grouping and x-axis | 00:00–05:30 IST orders on the previous day's point |
| M4 | Top products / retailers / executives, status donut | `>= 'YYYY-MM-01'` (UTC), no upper bound | month started 05:30 IST on the 1st |
| M5 | Retailer home "Spend this month" | `order_date >= 'YYYY-MM-01'` (UTC), no upper bound | same; and its queries filtered by retailer only, without tenant |

## 2. Daily definition: attribution to the creator

**Today's Approved Sales** = orders whose recorded creator (`orders.placed_by_user_id`) is the signed-in executive, in the caller's tenant, with status APPROVED…DELIVERED, placed (`order_date`) during today's IST day. COUNT and SUM(`total_amount`). **Nothing else**: no territory, retailer or `sales_executive_id` condition.

**Effect of retailer reassignment** (inspected and tested, `test_dashboard_today_approved.php` check 12):
- **Inspection:** nothing in the application rewrites an existing order's `sales_executive_id`. The only writer of `orders` is `OrderService::transition()`, which changes status/timestamps only. Retailer edits change `retailers.sales_executive_id` only. So orders keep the executive recorded when they were placed.
- **Previous candidate** (creator **and** `o.sales_executive_id` = executive): an ordinary reassignment already did **not** remove the executive's orders. The one case that did was an order whose executive link is NULL: `fk_orders_exec` is `ON DELETE SET NULL` (a hard-deleted executive row, or a direct database edit). Shown by running the new test against that version: 12/13, failing only at the NULL step (`evidence/reassignment_vs_previous_definition.log`).
- **This candidate:** the order stays credited to its creator in every case:
  - after the shop moves to SE2, SE1's card is unchanged and SE2's card gains nothing;
  - SE2's own later orders for that shop count for SE2 only;
  - with the order's executive link cleared, SE1 is still credited;
  - another tenant's executive is never counted.
- **Access is not broadened.** The aggregate returns only a count and a sum of the caller's own orders. Order details remain governed by the existing `Auth::orderScope`, all asserted in the test:
  - SE1 can still open the order after the shop moves (recorded executive unchanged);
  - SE2 cannot (404);
  - SE1 can no longer order for the moved shop (403, existing rule);
  - when the order's executive link is NULL, SE1 is still credited in the card, but `GET /orders/{id}` returns 404 to SE1. That is unchanged detail-access behaviour, so in that out-of-band case **the card counts an order the executive cannot open**.

## 3. Every affected widget and its exact definition

Only the date window changed, apart from the daily card in §2 and the retailer home's added tenant predicate.
- **Window:** Asia/Kolkata calendar boundaries converted to UTC in PHP, applied as **[inclusive start, exclusive next-period start)** on the raw column.
- **"Territory"** = `Auth::orderScope`: admin = own tenant; executive = orders carrying their `sales_executive_id`, including admin-/shop-placed orders for their shops.

| Widget | Ownership | Status | Date column & window | Amount / figures | Ranking |
|---|---|---|---|---|---|
| **Today's Approved Sales** (executive only) | **creator** (`placed_by_user_id`) + tenant | APPROVED…DELIVERED | `order_date`, IST today | COUNT, SUM(`total_amount`) | — |
| Today's sales (admin card, `today.*`) | territory | received: any · "approved": APPROVED…DELIVERED | `order_date`, IST today | SUM(`total_amount`), weight, counts | — |
| **Monthly Sale** + "Sales this month" hero | territory | APPROVED…DELIVERED | `order_date`, IST month | SUM(`total_amount`), SUM(`total_weight_kg`), COUNT | — |
| Monthly Sale MoM % | territory | APPROVED…DELIVERED | `order_date`, last month's first N days (N = IST day of month, capped) | SUM(`total_amount`) | — |
| **Approved Bills** | territory | **any** current status (approved-then-cancelled still counts); "awaiting pack" = APPROVED now, undated | `approved_at`, IST month | COUNT, SUM(`total_amount`), weight | — |
| Approved Bills MoM % | territory | any | `approved_at`, last month's first N days | COUNT | — |
| **Sales trend — last N days** | territory | all except CANCELLED/REJECTED (**PENDING included**) | `order_date`, [00:00 IST (N−1) days ago, 00:00 IST tomorrow), grouped by **IST date** | per day: COUNT, SUM(`total_amount`), weight | by date |
| **Top products** | territory | APPROVED…DELIVERED | `order_date`, IST month | per product snapshot: SUM(quantity), SUM(weight_kg), SUM(`order_items.line_total`) | revenue desc, top 5 (3–20) |
| **Top retailers** | territory | APPROVED…DELIVERED | `order_date`, IST month | per shop: COUNT, SUM(`total_amount`), weight | revenue desc, top 5 |
| **Top sales executives** | **whole tenant, also when an executive is signed in** (existing design); orders with an executive | APPROVED…DELIVERED | `order_date`, IST month | per executive: COUNT, SUM(`total_amount`), SUM(`total_weight_kg`) | **weight** desc, top 5 |
| **Order status — this month** donut | territory | **every** status | `order_date`, IST month | COUNT per status | — |
| **Retailer home "Spend this month"** (RETAILER) | the signed-in shop **and its tenant** (tenant predicate added to every query on the page) | APPROVED…DELIVERED | `order_date`, IST month | COUNT, SUM(`total_amount`), SUM(`total_weight_kg`) | — |
| Retailer home "Lifetime purchases", status counts, recent orders | the signed-in shop and its tenant (tenant predicate added) | as before | undated (unchanged) | as before | recent: newest 10 |

**Reconciliations** (asserted at every pinned instant; only where definitions match):

| Pair | Same definition? | Asserted |
|---|---|---|
| Top retailers ↔ Monthly Sale | yes | Σ revenue = Monthly Sale; Σ orders = its count |
| Donut ↔ orders received this month | yes | Σ slices = `month.ordersReceived`; Σ APPROVED…DELIVERED slices = Monthly Sale count |
| Top products ↔ Monthly Sale | **no** (line totals exclude order `round_off`) | Σ = Monthly Sale − Σ round-off (exact) |
| Trend ↔ Monthly Sale | **no** (trend includes PENDING) | Σ this month's points = Monthly Sale + this month's pending |
| Top executives ↔ Monthly Sale | **no** for an executive (tenant-wide list) | the leaderboard is identical for admin and every executive; never another tenant |
| Retailer home ↔ Monthly Sale | **no** (one shop vs a territory) | in the real-clock example both equal ₹1,100 only because every order is for that shop |
| Today's Approved Sales ↔ today's territory figures | **no** (creator vs territory) | not reconciled; differences documented in §2 |

## 4. Effects on the admin dashboard (and on the other roles)

| Element | Changes? | How |
|---|---|---|
| Admin: Today's sales | yes | IST day; "billed" → "approved"; hint wraps |
| Admin/executive: Monthly sale + hero + MoM | yes | 00:00–05:30 IST on the 1st now in the new month; correct previous month on the 31st / 29–31 March |
| Admin/executive: Approved Bills + MoM | yes | approvals 00:00–05:30 IST on the 1st now in the new month |
| Admin/executive: Sales trend | yes | IST days; last point is IST today |
| Admin/executive: Top products / retailers / executives, status donut | yes | same IST month as Monthly Sale; ranking rules unchanged (positions can shift on the 1st) |
| Executive: Today's Approved Sales | yes (new card) | creator-attributed, §2 |
| **Retailer home: "Spend this month"** | yes | IST month; page restricted to the shop and its tenant (figures for a real retailer are unchanged apart from the boundary) |
| Unchanged | — | Active sales persons, Total products, Pending approval, Active retailers, Lifetime revenue, Incentive status, Target achievement, retailer "Credit available" |

Real-clock example on synthetic data (boundary 1 Oct 2026 00:00 IST, all orders for shop A2; `evidence/month_scenarios_*`, `month-*.png`):

| October | Production | **P24** = expected from stored rows |
|---|---|---|
| Monthly Sale (admin, executive) | ₹600 · 1 | **₹1,100 · 3** |
| Approved Bills | 1 / ₹600 | **4 / ₹1,500** |
| Trend 30 Sep / 1 Oct | ₹1,500 / ₹0 | **₹500 / ₹1,000** |
| Top retailers / products / executives (Σ) | ₹600 each | **₹1,100 each** |
| Status donut | APPROVED 1 | **APPROVED 3, PENDING 1** |
| **Retailer home, shop A2 "Spend this month"** | ₹600 · 1 | **₹1,100 · 3** |
| Retailer home, another shop's login | ₹0 · 0, no orders listed | **₹0 · 0, no orders listed** |

## 5. Changes

| File | Change |
|---|---|
| `backend/files/src/Http/Controllers/DashboardController.php` | **Daily:** `todayApproved` by creator + tenant; `today` on the IST day. **Monthly:** `windows()` for Monthly Sale, Approved Bills, both MoM; `salesTrend()` on IST days. **Widgets:** `topPerformers()` on the IST month window. **Retailer home:** `myOrders()` month on the IST window; tenant predicate on its order and shop queries. Diffs in `backend/patches/`: full vs production; `monthly_only_vs_daily`; `widgets_only_vs_monthly`; `creator_rule_and_retailer_home_vs_widgets`. |
| `apps/web/src/pages/DashboardPage.tsx` | executive card "Today's Approved Sales"; "billed" → "approved"; admin today hint wraps |
| `apps/web/src/components/ui/index.tsx` | opt-in `StatCard.wrapHint` (default unchanged) |
| `apps/web/src/components/layout/NotificationBell.tsx` | a new `ORDER_*` notification from the **existing** 60 s poll refreshes `['dashboard']`/`['orders']` (no new request) |

Unchanged: `Clock.php`, routes, every other backend file, target progress, incentives.

### The test clock cannot be driven from outside
`DashboardController::$now` is `private static`, default `null` = the real clock.
- **Static check:** nothing in `src/` or `public_html/index.php` assigns it, reads an `X-Test…` header, or uses reflection. The controller reads no request input except the existing `?days=` and `?limit=` (asserted in the month test).
- **HTTP check:** through the **real** front controller with a normal sign-in (admin, executive and retailer), attempts to move "now" to 2030 or impersonate another role, tenant, retailer or executive were all ignored: `X-Test-*` headers, query parameters, cookies and a JSON body all gave responses identical to a plain request. **37/37** (`evidence/clock_override_check.log`).

## 6. Verification

| What | Environment | Result |
|---|---|---|
| `test_dashboard_month_boundaries.php`: "now" pinned 1 ms before / exactly at / 6 h after 00:00 IST on 1 Nov 2026, 1 Jan 2027, 1 Mar 2027 (common Feb), 29 Feb 2028, 1 Mar 2028, plus 31 Oct, 31 Dec 23:59:59.999, 29 Mar 2027, 31 Mar 2028, 29 Feb 2028 23:59:59.999. Fixtures 1 ms either side and at 05:29:59, with line items, round-offs, a soft-deleted order and a second tenant. Every widget × admin, both executives, the other tenant's admin; **retailer home × two shops**; reconciliations; access; forged cross-tenant retailer; clock-override source scan | PHP 8.2.33 + MariaDB 11.8.9 (UTC, READ-COMMITTED) | **124/124** |
| Same test against 6 mutants, each re-introducing one old behaviour | same | bare month dates **58 fail** · previous-month overflow **22** · UTC trend days **52** · old top-performers/donut start **41** · old retailer-home month start **16** · retailer home without tenant **1** (the forged cross-tenant check) (`evidence/month_test_mutants.log`) |
| `test_dashboard_today_approved.php` (daily rule, incl. retailer reassignment and NULL executive link) | same | **13/13**; the previous candidate's rule: 12/13 (fails only at the NULL link); production: daily card absent |
| Full backend suite, **unchanged production baseline** | same | **77/78 files, 1,597 assertions**; the only failure is the known `test_ca_sales_export.php` GST-warning assertion (undeployed GST rounding release; identical to the P22 record) |
| Full backend suite, **P24 candidate**, no other traffic | same | **79/80 files, 1,734 assertions** (= 1,597 + 124 + 13); the same single failure; every other file identical to baseline |
| ↳ note | | A first candidate run made **while browser checks were hitting the same database server** also failed `test_delivery6c.php` check 15, which counts queries with the server-wide `SHOW GLOBAL STATUS 'Questions'`. Re-run alone: 17/17 twice on the candidate and twice on the baseline; then the full quiet run above. Kept as `evidence/backend_full_php82_candidate_concurrent_traffic.log` and `delivery6c_quiet_rerun.log`. |
| Real-clock scenarios (full front controller) | local | daily **16/16**; month + widgets + retailer home **4/4** (admin, executive, two retailers) |
| **Real-clock reproduction of the report, no timestamps moved** | local, run at **00:00:31 IST on 12 Oct** (18:30:31 UTC) | production backend: four orders placed and approved → **"0 received · 0 billed · ₹0"** at every stage; P24: **2 → 4 orders, ₹449.99 → ₹1,099.98**, 16/16 (`evidence/scenarios_*_after_midnight_real_clock.log`) |
| Frontend vitest / `tsc` / build | | **928/928**; clean; index **77d24c99…** |
| Browser, production vs P24 on the same data | Chromium | monthly: admin / executive / retailer at 390 and 1366 px (full page) as in §4, no sideways scroll; daily: executive card as in §2, 24/24 layout rows clean |
| Deployment rehearsal | simulated server (PHP 8.2.33 image, production layout + recorded production `src/` and live build, 30-row ledger) | preflight ALL PASS; frontend-before-backend refused; backup → backend (174bc0fa…) → frontend (77d24c99…) → server check ALL PASS; rollback restored cd58d40b… / ab02c1eb…; redeploy ALL PASS (`evidence/rehearsal.log`) |

### Refresh after approval: what is and is not established

| Run | Result |
|---|---|
| Foreground, page visible and focused (`refresh_check_foreground.json`, plus 3 earlier isolated runs) | **6/6** updated 60–61 s after approval: the bell's poll fires at 60.3 s, sees the new `ORDER_APPROVED` notification, and the summary is refetched at once |
| Return to tab (`refresh_check_return-to-tab.json`): tab marked hidden right after load (**emulated** `visibilitychange`; headless Chromium does not hide tabs by itself), approval, 75 s wait, tab shown again | **3/3**: while hidden, **0 polls** and the card did not change; on return the card updated in **0.3 s** (React Query refetches on focus) |
| Full browser runs (`browser.log`) | earlier rounds: updated at 59 s and 60 s; one run in the previous round: **no update in 75 s, and the page made no poll request at all in that window**; this round: **updated at 60 s** |

**Uncertainty.** The one missed run is **not conclusively explained**.
- **What it looked like:** no poll request for 75 s. That is exactly what a page React Query considers hidden or unfocused would do (its interval poll runs only while `focusManager.isFocused()`), and it matches the emulated return-to-tab behaviour.
- **What is not known:** that the page was in fact hidden. Visibility and focus were not logged in that run; they are now logged in `p24_refresh_check.js`. Timer throttling in the headless browser, or something else, is not excluded.
- **What can be stated:**
  - while the app is open in the foreground, the card updates within about a minute of approval (6/6);
  - when a poll is missed because the page is hidden, returning to it updates the card at once (3/3);
  - there is no guaranteed upper bound, because there is no server push (stream reconnection is out of scope).

## 7. Deployment (only after the approval in §10)

One SSH session, one step at a time; each must succeed before the next. **Backend before frontend**: the old frontend ignores the new key and simply shows the corrected figures; the new frontend on the old backend would show ₹0 on the executive card. Step 5 refuses to run before step 4.

1. Upload this package to `~/release_staging/P24_TODAY_APPROVED_SALES_2026-10-11/` (mode 700), then `sha256sum -c SHA256SUMS`.
2. `bash tools/1_preflight_readonly.sh` → **PREFLIGHT: ALL PASS** (97 src = recorded baseline, controller ab02c1eb…, routes 976d7b73…, index cd58d40b…, 60 new assets / 0 clashes, PHP 8.2, MariaDB 11.8 READ-COMMITTED, **connection time zone UTC**, `ix_orders_exec` present, ledger 30). Any FAIL: stop.
3. `bash tools/2_backup_before_release.sh` → `~/sadms_release_backups/pre_p24_<UTC>/`.
4. `bash tools/4_install_backend.sh` → "installed file = package (**174bc0fa…**)". From this moment every date window in §3 is IST, on the current (old) frontend, including the retailer home.
5. `bash tools/5_install_frontend.sh` → 60 added, 18 identical, none overwritten; `index.html` → **77d24c99…** last.
6. `bash tools/6_post_deploy_server_check.sh <backup dir>` → **SERVER CHECK: ALL PASS** (ledger stays 30; business counts may only grow).
7. The **owner** runs `tools/7_post_deploy_web_check.sh` on their own computer as Super Admin (read-only).
8. By hand, read-only, each user on their own device:
   - **Admin:** month figures, leaderboards and donut agree with the Orders list for this month (IST).
   - **Sales Executive:** the first card reads "Today's Approved Sales · N orders · Orders placed today and approved by Admin."
   - **Retailer:** "Spend this month" shows this month's approved orders for that shop.
   - No test orders or approvals.

**Expect** (not a fault): figures may differ from earlier screenshots by orders or approvals made between 00:00 and 05:30 IST on recent mornings or on 1 October; leaderboard positions can move for the same reason.

## 8. Rollback

`bash tools/9_rollback.sh <backup dir>` restores `index.html` (**cd58d40b…**) first, then `DashboardController.php` (**ab02c1eb…**).
- This restores the daily, monthly, widget and retailer-home behaviour together; one file, no partial rollback. Rehearsed.
- No database change exists, and the dump is **never** restored for this rollback.
- The 60 new assets stay on disk, unreferenced. After a rollback, preflight reports "0 new assets" as FAIL; that is expected. To redeploy, re-run steps 4–6.

## 9. Final scope and unresolved findings

**In this release:** the Today's Approved Sales card (creator + tenant); IST day/month boundaries for today's figures, Monthly Sale, Approved Bills, both MoM comparisons, the sales trend, top products / retailers / executives, the status donut and the retailer home's month; a tenant predicate on the retailer home; "billed" → "approved" labels; refresh via the existing notification poll.

**Outside, by decision:** targets (UTC `CURDATE()` period selection), incentives, notification labels (the "New"/camelCase mismatch), live-stream reconnection.

**Unresolved findings:**
1. **Refresh:** one full-run miss not conclusively explained (§6). Expected behaviour is "within about a minute while the app is in the foreground, or on returning to it"; no hard upper bound.
2. **Credit vs access:** in the out-of-band case of an order whose executive link is NULL, the card counts an order the executive cannot open (§2). This occurs only after a hard delete or a direct DB edit.
3. **Leaderboard visibility:** "Top sales executives" shows the whole tenant to every executive. That is existing design and was preserved; flagged only because it is the one widget not limited to the viewer's territory.
4. `Clock::monthStart('±1 month')` still overflows for its other callers; this controller no longer uses it.
5. `test_delivery6c.php` check 15 is sensitive to other traffic on the same database server (server-wide query counter); test-harness issue, unchanged code.
6. **Displayed dates are UTC dates (new finding, not fixed).** The retailer home's *Recent orders* lists orders placed at 00:00, 00:30 and 01:00 IST on 1 Oct as **"30 Sept 2026"** (`evidence/month-candidate-ret1-1366.png`, and the same on production). The API returns UTC timestamps without a zone, and the page formats them as local dates. Other screens that print order dates likely behave the same; not investigated beyond this page. It is a frontend display issue outside this release's figures.
7. Pre-existing and untouched: the hero's "KG delivered" is approved-or-later weight; the 320 px header is ~10 px too wide.

## 10. Approval

Deployment proceeds only when the owner writes, in this conversation, exactly:

> **I approve deployment of P24_TODAY_APPROVED_SALES_2026-10-11 to sadms.shop: the one backend file DashboardController.php (174bc0fa) with the daily creator-attributed card and the IST day/month fixes for the dashboard widgets and the retailer home, and the frontend build index.html 77d24c99. Backup first, backend before frontend, follow the package steps in order, stop and roll back on any failed check. Do not change coupgrade.com.**

Anything else does not count as approval.
