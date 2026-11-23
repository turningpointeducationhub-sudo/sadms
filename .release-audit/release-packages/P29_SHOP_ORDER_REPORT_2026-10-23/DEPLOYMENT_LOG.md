# P29 — DEPLOYMENT LOG (production sadms.shop)

**Deployed 2026-10-22 20:49:40–20:50:19 UTC (attempt 3). Step 5 SERVER CHECK: ALL PASS (20:50:24Z, single run).**

* Approval: owner's exact MANIFEST §A wording (re-verified word for word and against every application-file hash before each
  attempt). Retries authorised by the owner after attempt 1 (CDN self-redirect fix) and attempt 2 (step 3 readiness rule).
* Exclusive production access confirmed by the P28d session before each attempt.
* Earlier attempts: 1 stopped at preflight (no change) — `../P29_ATTEMPT1_STOPPED_AT_PREFLIGHT_2026-10-22.md`;
  2 rolled back after step 5 (production returned to exactly P28d) — `../P29_ATTEMPT2_ROLLED_BACK_2026-10-22.md`.

| Time (UTC) | Step | Result |
|---|---|---|
| 20:48:38 | read-only review | no web access log available on the account; PHP error log unchanged since 2026-10-16; CDN probe: unknown `.xlsx` path → 307 to itself (no PHP header) on 3 consecutive requests |
| 20:49:12 | upload | archive 5790f14d… = local; server SHA256SUMS OK (244); attempt-2 staging kept as `…attempt2_rolled_back` |
| 20:49:18 | 1 preflight | ALL PASS (src = P28d 102, routes 6f0b080e, index a8335be9, index.php 52bb17d4, ledger 33, PHP 8.2.34, P29 routes 404) |
| 20:49:29 | 2 backup | **`/home/u339720665/sadms_release_backups/pre_p29_20261022_204929Z`** — BACKUP_SHA256SUMS verified (6 files, 7.5 MB) |
| 20:49:40 | 3 backend | ShopOrderReportService 99783de9, ShopOrderReportController 7b55a36f, routes.php 05dd55a2 (last); = package, 644. Readiness: `.xlsx` routes answered 404 in 4 rounds during the first 18 s (each immediately re-requested → 401 from PHP via another CDN edge); count reset each time; **all four routes 401 in 5 consecutive rounds at 29 s** |
| 20:50:19 | 4 frontend | index.html → 97b00049; 0 assets added (82 already identical from attempt 2) |
| 20:50:24 | 5 server check | **ALL PASS** — 3 files = package; src 104 = expected; 86 files 644; no leftovers; index.php unchanged; index 97b00049; no file removed/changed except index.html; counts unchanged (orders 2194, order_items 5538, retailers 1280, invoices 1973, payments 5, stock_movements 5500, ledger 33); HTTP / and 67 assets with package bytes; 4 P29 routes 401; P28d and Sales Reports routes 401 |
| 20:50:35 | P28d preserved (P28d tools/6, read-only) | only the 4 expected P29 differences; M14, loading gate live since 19:19:15.725, both triggers, no bypass window, control ACTIVE/DISABLED, 20/20 plans unchanged, 0 P28d files changed besides routes.php |

Cause of attempt 2's 404 (open): attempt 3's evidence fits CDN edges briefly serving a 404 for the `.xlsx` URLs probed by the
preflight (only `.xlsx`, different edges, PHP answering 401 immediately after) better than a stale PHP worker (which would also
hit the extensionless routes) — not proven (the failing response itself was not captured).

## Owner's signed-in checks — `POST_DEPLOY_CHECKLIST.md`

All 12 **PENDING** (not performed; to be done by the owner while signed in as Super Admin).

## Rollback (if needed)

`bash tools/9_rollback.sh /home/u339720665/sadms_release_backups/pre_p29_20261022_204929Z --check`, then without `--check` only if
it passes. Run P29's rollback BEFORE ever using P28d's own `tools/9_rollback.sh`.
