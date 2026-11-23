# P29 — Shop-wise Order Report (read-only report + two Excel downloads + printable summary)

**Status: PACKAGED, NOT DEPLOYED. Requires the owner's exact approval (§A). Requires P28d to be live first (§1).**
Client request 2026-10-22: choose a shop and a period (date range, or month + year), see every order that shop placed,
download the summary and the complete details. coupgrade.com and the CRM are out of scope.

## 1. Required baseline — the deployed P28d (and nothing else)

P28d was deployed 2026-10-22 19:18–19:20 UTC (`P28D_LOADING_CONFIRMATION_2026-10-22`). P29 is built on exactly that state:

| Item | Required live value |
|---|---|
| `src/` | the 102 PHP files of `P28D…/backend/EXPECTED_SRC_AFTER_P28D.sha256` (copied here as `backend/EXPECTED_PRODUCTION_SRC.sha256`) |
| `src/routes.php` | `6f0b080e0b4c5ed0d29da79a89db5fbfb6315a4be8c772490adac37bc064b0ed` (the only file P29 replaces) |
| `public_html/index.html` | `a8335be9e7b9ebefe18adc7f92686d2b8de7e8dd2194c3f22c07d16b9e6a3eaf` (P28d) |
| `public_html/index.php` | P25 `52bb17d4…` (not touched) |
| Migration ledger | 33 rows, M14 applied (P29 adds **no** migration) |

`tools/1_preflight_readonly.sh` checks all of this freshly and stops otherwise. The P29 source tree is the P28d tree
(verified byte-identical, incl. the final P28d wording revision: TripLoadingService 292eaa57, frontend a8335be9) plus the
P29 files only — the assembler (`tests_not_deployed/local_tools/assemble_package.sh`) refuses
any other difference.

## 2. Contents

| Part | What | sha256 |
|---|---|---|
| `src/Domain/ShopOrderReportService.php` | **new** — filters (shop, from/to or month, status), shop search / lookup by id, summary, paginated orders with lines, chunked export iterator, file names; read-only | `99783de9225a880e3576c80d5b073c9a8f6573a2fceeeddd7885735a91c16ddd` |
| `src/Http/Controllers/ShopOrderReportController.php` | **new** — 4 handlers + Summary and Complete Details workbooks (PhpSpreadsheet, already in vendor/) | `7b55a36f67d42b62cfb46eea2008a62a95e13328d6c30cfe6cdccabdca854e73` |
| `src/routes.php` | P28d file **+1 `use` line + one block of 4 GET routes, SUPER_ADMIN** (no P28d line removed — `backend/patches/routes.php.diff`) | `05dd55a220d8fd9131d2c8bc98a00de50bc014cfdca79be9be86c3c1f9f18b81` (replaces `6f0b080e…`) |
| Frontend | build **`index.html` 97b00049dde9889f55399d9d0fd719554043b92f833af3fb090306096f6ff12e**, 83 files, 65 new assets, 0 clashes; new page `/shop-order-report`, nav entry (Performance), Retailers row shortcut; source diffs in `frontend/src_patches/` | `frontend/UPLOAD_FILES.sha256` |
| Migration / dependency / data change | **none** | — |

API (all GET; 401 signed out, 403 for any role but SUPER_ADMIN; tenant from the session; another company's shop = 404):
`/reports/shop-orders/shops?search=|shopId=`, `/reports/shop-orders?shopId=&from=&to=|month=YYYY-MM[&status=][&page=&perPage=]`,
`/reports/shop-orders/summary.xlsx`, `/reports/shop-orders/details.xlsx` (same filters).

## 3. Report definitions (printed on screen, in print and in both workbooks)

* **Date basis**: order placed date (`orders.order_date`), India time. Selected dates → UTC range
  `[From 00:00 IST, To+1 00:00 IST)`: both days included in full. Not invoice, dispatch or delivery date. This Month = 1st to
  today; Last Month / Month & Year = whole month; custom range ≤ 366 days; reversed range refused.
* **Total orders**: distinct orders (from `orders` alone — lines/invoices/payments can never multiply a count or a total).
* **Order value**: recorded `orders.total_amount` (as placed, incl. GST and round-off) of orders **not Cancelled or Rejected**;
  Cancelled and Rejected each shown separately (count + value). Not revenue, not money due: no payments, credit notes,
  refunds or delivery shortfalls applied. Pending orders are included and visible in the status breakdown.
* **Lines**: as recorded on the order (product name/SKU/HSN/unit, rate, discount, GST, line total) — never today's prices.
  Quantities per unit only (never added across units). Line totals exclude the order-level round-off; the Order Items
  sheet carries no order totals.
* **Downloads** contain every matching order (keyset chunks of 500), never only the visible page; a selection above
  5,000 orders / 40,000 lines is refused with a message (never cut).
* Free text is written as text and a leading `= + - @` is neutralised (no spreadsheet formulas). File name
  `Shop_Order_Details_<shop>_<from>_to_<to>.xlsx` (A–Z 0–9 - only; falls back to the shop code).

## 4. Who can use it — Super Admin only

SADMS has no separate "Admin" role (`users.role` = SUPER_ADMIN, SALES_EXECUTIVE, RETAILER, DRIVER); the requirement's
"Admin and Super Admin" maps to SUPER_ADMIN. No other role's permissions change. Details: `ROLE_MAPPING.md`.

## 5. Deployment (owner approval §A first) — run on the server from the staged package

```
cd ~/release_staging/P29_SHOP_ORDER_REPORT_2026-10-23
bash tools/1_preflight_readonly.sh                 # must end PREFLIGHT: ALL PASS — fresh, read-only
BK=$(bash tools/2_backup_before_release.sh)        # full DB dump + src + index.html + routes.php; prints the backup dir
bash tools/3_install_backend.sh                    # 2 new files, routes.php LAST; then waits for ALL 4 routes = 401 (rule below)
bash tools/4_install_frontend.sh                   # new assets, index.html last
bash tools/5_post_deploy_server_check.sh "$BK"     # must end SERVER CHECK: ALL PASS
```

**Step 3 readiness rule (owner, 2026-10-23, after attempt 2):** after the files are in place, all four P29 routes must answer
**401** (signed out) in **5 consecutive rounds, 2 s apart**; any other answer from any route resets the count and is printed with
evidence (status, whether PHP answered, CDN/cache headers, body start); after **180 s** without that, step 3 stops with exit 6
= deployment failure → guarded rollback (§6). A fixed delay is not used; a 404 is never accepted. Step 5 stays an independent,
complete check and is never re-run to obtain a pass. Attempt 2 (2026-10-22 20:19Z): step 3 waited for one route only; step 5,
5 s later, got 404 from `summary.xlsx` (the other three 401); 16 s later it answered 401 from PHP. Cause not confirmed —
hypotheses: a PHP worker still on the cached previous routes.php, or the CDN replaying the 404 that the preflight probe got for
the same `.xlsx` URL 33 s earlier. Guarded rollback ran; P28d's own check ALL PASS. Record:
`release-packages/P29_ATTEMPT2_ROLLED_BACK_2026-10-22.md`.

**CDN note (attempt 1, 2026-10-22 20:11 UTC, stopped at step 1, production unchanged):** the Hostinger CDN (`server: hcdn`)
intermittently answers with an HTTP 307 redirect to the same URL. Every HTTP check in the tools now retries such a
self-redirect (at most 3 times, 1 s apart) and judges the final answer; a redirect to any other URL is never followed and
fails the check. Rehearsed with a CDN imitation (every first request redirected to itself; and a foreign redirect → FAIL).
Record: `release-packages/P29_ATTEMPT1_STOPPED_AT_PREFLIGHT_2026-10-22.md`.

Upload as before: `COPYFILE_DISABLE=1 tar | ssh sadms-hostinger`, `sha256sum -c SHA256SUMS` on the server. Every installed
file is set to mode 644 by the tools (the P28a incident). Stop on any failed check. Then the owner's signed-in checks:
`POST_DEPLOY_CHECKLIST.md`.

## 6. Rollback — `tools/9_rollback.sh <backup dir>` (owner's rule, 2026-10-23)

* **Step 1 (preflight) fails → STOP.** Nothing has been changed; do not run step 2 or any rollback. Report and wait.
* **A step fails after changes began (step 3 or later) →** first `bash tools/9_rollback.sh "$BK" --check` (read-only), then
  `bash tools/9_rollback.sh "$BK"` with the verified step-2 backup. Before changing anything the tool confirms that no
  concurrent or later deployment would be overwritten — it refuses (exit 7) if a release backup newer than this one exists,
  if any live `src/` file is neither the P28d nor the P29 version, if a P28d file is missing, or if the live `index.html` is
  neither P28d `a8335be9…` nor P29 `97b00049…`. A refusal means: stop and investigate, never force. A partial P29 install
  (stopped mid-way) is accepted and cleaned up.


P29 creates no records, changes no setting and has no migration, so the code rollback is always safe: P28d `index.html`
first, then the P28d `routes.php`, then the two P29 files are moved into the backup directory; verifies `src/` = the 102
P28d files and that the P29 routes answer 404 while P28d's routes still answer. New assets remain (unreferenced, harmless).

**Rollback order with P28d:** once P29 is live, do **not** use P28d's own `tools/9_rollback.sh` before rolling P29 back first
(it restores P28c's routes.php and would leave the two P29 files unreachable but present). P28d's own
`tools/6_post_deploy_server_check.sh` reports 4 expected differences while P29 is installed (routes.php, whole src/,
index.html, HTTP /) — use P29's step 5 instead; after a P29 rollback P28d's step 6 is ALL PASS again (rehearsed).

## 7. After deployment — what is reported

Step-1 to step-5 outputs as printed, the backup directory (step 2 prints it, `BACKUP_SHA256SUMS` verified), and the owner's
signed-in checks (`POST_DEPLOY_CHECKLIST.md`) listed as **pending** until the owner actually performs them — never marked
passed on the owner's behalf. Recorded in `DEPLOYMENT_LOG.md` of this package and in `release-packages/DEPLOYMENT_LOG.md`.

## 7a. Verification (evidence in `evidence/`)

| Check | Result | Evidence |
|---|---|---|
| P29 backend suite (filters, validation, shop lookup by id, tenant isolation, boundaries 00:00:00.000 / 23:59:59.999 IST, months, cancelled/rejected, historical rates, pagination, 1,100-order 3-chunk export, formula injection, all 4 routes over HTTP: 401/403/404/422/200, read-only checksums) | **23/23** on PHP 8.5.9 and **23/23** on PHP 8.2.33 | `test_shop_order_report_php85_final.log`, `…_php82_final.log` |
| Frontend | `tsc` clean; vitest **1026/1026** (92 files; incl. 15 page tests: shop required, duplicate names, periods, rejected filter keeps the shop and filters and is corrected without reselecting, unknown shop id, phone cards, downloads, reset) | `frontend_vitest_P29.log` |
| Full backend suite | 86/87 files, 2,106 assertions (run 2026-10-22 18:33–18:44 UTC, alone) — the one file is `test_ca_sales_export.php` (env: resets only on 3306); after that run only P29's own files and the rebase onto final P28d changed, re-verified by the P29 suite and by hash identity with the deployed P28d | `backend_full_suite_P29_php85.log`, `rebase_onto_final_P28d/` |
| CA / Tally | 45/46 on 3306 = the known GST-package "rate mismatch" failure, identical on P28d; all CA files byte-identical to production; GST logic not touched | `CA_TALLY_BASELINE_COMPARISON.md` |
| Workbooks | Summary / Orders / Order Items; widths, bold frozen headers, autofilter, real dates (IST), `#,##0.00` / `#,##0.000`; totals = screen; 1,100 of 1,100 orders | `xlsx_inspection.txt`, `xlsx_from_tests/`, `xlsx_downloaded_in_preview/` |
| Screen (fictional data) | desktop 1360 px + phone 390 px: no page overflow, no write request, downloads + print work, Retailers shortcut | `tests_not_deployed/preview/screenshots/` |
| **Rehearsal** (PHP 8.2 container; simulated server in the deployed P28c layout; DB clone of fictional `sim_prod_p28c`; **P28d installed with P28d's own tools** → a8335be9 / 6f0b080e / 102 files / ledger 33) | refusals (frontend before backend, backend before backup); preflight ALL PASS; backup verified; backend (new code after 1 s); frontend; server check ALL PASS; every route 401 / 403 (Sales Executive, Driver) / 200 (Super Admin); report = direct SQL (4 orders, ₹1,500.00, 1 cancelled); both downloads with the right file names, details workbook valued sum = report; P28d loading-check route still 200; business-data fingerprint unchanged; step 5 FAILS on an unreadable file and a changed src file; rollback → index a8335be9, routes 6f0b080e, src/schema/data fingerprints = P28d, P29 routes 404, **P28d's own server check ALL PASS**; redeploy ALL PASS; all 86 installed files 644; **route availability (owner rule): delayed (404 for 12 s) → step 3 waits, then 5 good rounds; intermittent (~40 % 404 for 20 s) → count resets, then passes; permanent 404 → step 3 stops exit 6 → `--check` passes → rollback → P28d's own check ALL PASS**; **preflight failure (live index not P28d) → stopped, nothing changed, no backup, no rollback**; **rollback guard**: `--check` read-only and allowed, refused with nothing changed for a later backend change, another frontend and a newer release backup; a partial install (new files only) rolled back to exactly P28d | `rehearsal_P29.log`, `tests_not_deployed/local_tools/rehearse_P29.sh` |

## 8. Known, not part of P29

* `ISSUE_ORDER_DATE_FILTER_TIMEZONE_2026-10-23.md` (copy in `evidence/`): the Orders list and Order Summary/Sales Reports date
  filters compare UTC with India dates (00:00–05:29 IST orders shift a day). P29 is correct and does not change them.
* A rejected filter (e.g. a range over 366 days) shows the error with the shop and the entered filters kept; the user corrects
  the dates and applies again.

## A. Approval wording (the owner copies this exactly to authorise production)

> **I approve deployment of P29_SHOP_ORDER_REPORT_2026-10-23 to sadms.shop on top of the deployed P28d state (src/ 102 files with routes.php 6f0b080e0b4c5ed0d29da79a89db5fbfb6315a4be8c772490adac37bc064b0ed, M14 applied, ledger 33, frontend index.html a8335be9e7b9ebefe18adc7f92686d2b8de7e8dd2194c3f22c07d16b9e6a3eaf), consisting of: the backend files (sha256, installed with routes.php last) src/Domain/ShopOrderReportService.php 99783de9225a880e3576c80d5b073c9a8f6573a2fceeeddd7885735a91c16ddd (new); src/Http/Controllers/ShopOrderReportController.php 7b55a36f67d42b62cfb46eea2008a62a95e13328d6c30cfe6cdccabdca854e73 (new); src/routes.php 05dd55a220d8fd9131d2c8bc98a00de50bc014cfdca79be9be86c3c1f9f18b81 (replacing 6f0b080e0b4c5ed0d29da79a89db5fbfb6315a4be8c772490adac37bc064b0ed); and the frontend build index.html sha256 97b00049dde9889f55399d9d0fd719554043b92f833af3fb090306096f6ff12e — a read-only Shop-wise Order Report for Super Admin only, with no migration, no new dependency and no change to orders, stock, invoices, payments, credit notes, returns or CA/Tally exports. Step 1 must confirm, read-only and fresh, the deployed P28d state; step 2 must complete and verify the backup; every installed file must be mode 644; step 5 must pass in full. Stop on any failed check and roll back with tools/9_rollback.sh. Do not change coupgrade.com or the CRM.**
