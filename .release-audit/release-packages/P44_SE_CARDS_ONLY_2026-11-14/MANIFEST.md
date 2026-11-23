# P44 — Sales Executive booking cards ONLY (2026-11-14)

**Status: prepared and rehearsed locally. NOT deployed. No production access was made.**

## 0. Scope — one release, nothing else
Adds **Today's Bookings** and **Today's Booking Amount** to the Sales Executive dashboard. Each executive sees their own bookings only; the figure definition is the Admin cards' (P32). Built on the live production state **P37** (latest deployment on record, 2026-11-06 21:48–21:50Z, index `f062ba6c…`).

| Part | Change |
|---|---|
| Backend | ONE file: `src/Http/Controllers/DashboardController.php` `52dcc759…` → `70db1e4e…`. No route (routes.php stays `c70599a1…`), no migration, no setting, no data written. |
| Frontend | The live P37 build plus ONLY the cards: `DashboardPage.tsx` and the five new text keys in `messages.en/hi/mr.ts`. `index.html` `f062ba6c…` → `52346af6…`; 86 assets + index (67 new, 19 already live, identical). |

**Not included, on purpose:** P39 (draft recovery), P40 (retailer form / GPS / photo), P41 (their merge), P42 (retailer-code race), P38 (Tally core), and the P43 unresolved-submission fix (that belongs to the draft code, which is not in this build). The combined **P43 package is untouched** and still waiting for real-phone checks.

## 1. Baseline (checked from the records, re-checked on the server by tool 1)
- Latest deployment: P37 (`release-packages/DEPLOYMENT_LOG.md`). Live frontend `index.html` = P37 dist `f062ba6c849366ba64b6b46dbae7020bf2e30173cb8cf9c87aa082518979708a`. Live `src/` = the P37 tree's 107 PHP files (`backend/EXPECTED_PRODUCTION_SRC.sha256`; identical to the P41 tree's backend). P37's own work-tree is the source of this build, so every already-deployed change (P28d … P37) is preserved: `diff` of the P44 and P37 trees shows exactly 5 source files differing (DashboardController, DashboardPage, 3 messages), plus tests.
- **Records are not the live server.** Tool 1 compares the whole live `src/` and `index.html` with that list and stops on any difference (for example if anything was deployed after P37).

## 2. Definitions (same as the Admin cards)
- Day: the India business day (`Clock::businessDayRangeUtc`, half-open: 00:00:00.000 IST in, next 00:00 out). Field: **`orders.order_date`** (not `created_at`; test 14 shows an order whose two fields differ is counted by `order_date` by the Admin card, the executive card and the Admin list alike).
- Orders: `source = SALES_EXECUTIVE` and created by a Sales Executive user of the same company (`OrderController::SALESPERSON_BOOKING_SQL`), not deleted, **every status** (cancelled and rejected included, on purpose — test 15), amount = `SUM(total_amount)`.
- These are **bookings** (orders taken), not delivered sales and not collections.
- Executive scope: additionally `placed_by_user_id` = the signed-in user; user id and company come from the session, never from the request.
- One row per order (no join), so an order is never counted twice; a retried submission (same key) is one order; an unsent draft or a failed submission creates nothing.
- Empty: 0 and ₹0.00. Failed request: error line and "—", never ₹0.00. Admin: unchanged. Other roles: no figure.
- Refresh: the cards read `['dashboard','summary']`; the order page already invalidates `['dashboard']` on success, so the figure updates after an order without reloading; also on opening the page and on window focus (30 s freshness).

## 3. Tests run for THIS package (nothing repeated from unrelated work)
| What | Result | Evidence |
|---|---|---|
| Executive booking suite (calculation, access isolation between executives and companies, IST day edges, pinned-clock midnight, retried/duplicate submissions, failed/draft not counted, soft-deleted, statuses, date field) | **15/15** (MariaDB 11.8, PHP 8.2) | `evidence/mariadb_suites/P44__test_dashboard_se_bookings.php.txt` |
| Admin booking cards (P32 rules, adjusted only for "executives now see their own figure") | **18/18**; baseline P37 18/18 | `…today_bookings…` both files |
| Approved-sales cards | **13/13**; baseline 13/13 | `…today_approved…` |
| Month-boundary suite | 123/124 on **both** P44 and the untouched P37 baseline; the one failure scans source for test hooks and matches a comment in `SalesReportService.php`, already live — unrelated, unchanged | `…month_boundaries…` |
| Frontend: card tests (12 + 10 P32) | **22/22** | `evidence/06_…` |
| Frontend: whole suite | **103 files, 1150/1150** | `evidence/07_…` |
| Typecheck | clean | `evidence/05_…` |
| Real Chromium (desktop 1280, phone widths 360 and 390; English, हिन्दी, मराठी; own-figure isolation; error state; Admin unchanged) | **22/22**, no sideways scroll | `evidence/11_…`, `evidence/screenshots/` |
| Install and rollback rehearsal of this exact package (simulated host from the live P37 state, fictional data, no `/dev/fd`) | Preflight and server check ALL PASS; executives get only their own figures (A 3 orders ₹2,620; B 2 ₹1,000; other company 1 ₹1,000; none 0); Admin 5 ₹3,620 = A + B; business data identical before/after; deliberate refusals work (wrong index, changed file, extra file, newer backup); rollback restores P37 exactly; redeploy passes | `evidence/12_rehearsal_final_package.log` |
| Reproducible build | a second build gave the same `index.html` 52346af6d2b5cee0… | `evidence/08_…` |
Honest limits of the tests: phone coverage is emulated Chromium, **not a real phone**; the refresh-after-order behaviour is tested at component level and relies on the existing order-page invalidation, not on a live end-to-end order; production-scale speed was not measured (the query has the same predicates as the live Admin card).

## 4. Install and rollback
Install: `tools/1_preflight_readonly.sh` → `2_backup_before_release.sh` → `3_install_backend.sh <backup>` → `4_install_frontend.sh` → `5_post_deploy_server_check.sh`. Rollback: `9_rollback.sh <backup> --check`, then `9_rollback.sh <backup>` → exactly the deployed P37 (nothing is written to the database, so nothing else needs undoing). Rollback refuses if anything newer was deployed after P44. Same pattern as P37; rehearsed on a simulated host without `/dev/fd`.

## 5. Relationship to the combined P43 package and to P42
- P44 and P43 both replace `DashboardController.php` and the frontend `index.html`; they are **alternatives**, never both. P43's tools refuse to run once P44 is live (live index no longer P37's), and P44's refuse after P43. To deploy P43 later, it must be rebuilt on the then-live state.
- P42 (`RetailerController.php`) touches no P44 file, but its P37-based preflight would refuse after P44 (whole-`src/` check), so it needs a rebase either way.

## 6. Limitations
Real-phone check not done for these cards (do `POST_DEPLOY_CHECKLIST.md` A on your phone after deployment; a fault is a rollback away). Not rehearsed on Hostinger itself. No peer-session all-clear exists yet; tool 1 re-verifies the live baseline on the server.

## 7. Hashes
Backend deploy file `70db1e4ee00082bdebf1601a24eaa95306df2d04f04fe611fa66019a7a460b1a` (replaces `52dcc7597fb27dec7547631567dcdedd2cb49e045a2f9a26adae538edf14336c`). Frontend index `52346af6d2b5cee00ffb7693c74331a653821d6fb611d002be31a35fb05a8461` (replaces `f062ba6c849366ba64b6b46dbae7020bf2e30173cb8cf9c87aa082518979708a`). `tools/_p44.sh` `1f88b2aeef5493df623d2c5f907c0aa67367dbbc04a1a75e4d7fb50bede43de2`; `tools/p44_check.php` `f311bfbaecbb87c16d252d1299b9f24d292f9bc9fbd1e9fdb9fa6df9301fdaf7`. Package list: `SHA256SUMS` (everything except itself and `APPROVAL_WORDING.md`).
