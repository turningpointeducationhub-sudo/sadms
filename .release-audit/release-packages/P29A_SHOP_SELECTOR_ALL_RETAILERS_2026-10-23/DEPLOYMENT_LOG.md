# P29a — DEPLOYMENT LOG (production sadms.shop)

**Deployed 2026-10-23 05:04:44–05:04:57 UTC. Step 5 SERVER CHECK: ALL PASS (05:05:02Z, single run).**

* Approval: owner's exact MANIFEST §A wording (verified word for word). Exclusive production access confirmed by the P28d
  session before upload. Full server output: `evidence/production_server_steps.log`.

| Time (UTC) | Step | Result |
|---|---|---|
| 05:04:21 | upload | archive 4ea476b1… = local; server SHA256SUMS OK (212 files) |
| 05:04:26 | 1 preflight | ALL PASS — src = P28d + P29 (104), service 99783de9, controller 7b55a36f, routes 05dd55a2, index 97b00049, index.php 52bb17d4, ledger 33, PHP 8.2.34, 4 report routes 401; company: 1,283 retailers (1,276 active, 2 inactive, 5 deleted) |
| 05:04:32 | 2 backup | **`/home/u339720665/sadms_release_backups/pre_p29a_20261023_050432Z`** — BACKUP_SHA256SUMS verified (7 files, 7.5 MB) |
| 05:04:44 | 3 backend | ShopOrderReportService **be7a8825**, then ShopOrderReportController **e6da03e7**; = package, 644; routes.php unchanged 05dd55a2; all 4 report routes 401 in 5 consecutive rounds after 9 s (no failed round) |
| 05:04:57 | 4 frontend | 64 assets added, 18 identical; index.html → **18aa5353** |
| 05:05:02 | 5 server check | **ALL PASS** — 2 files = package; src 104 = expected; routes unchanged; modes 644; no leftovers; index.php unchanged; nothing removed/changed but index.html; counts unchanged (orders 2197, order_items 5542, retailers 1283, invoices 1975, payments 5, stock_movements 5505, ledger 33); HTTP / and 66 assets with package bytes; 5 report URLs 401; P28d + Sales Reports routes 401; **installed selector (read-only, server-side): total 1,283 = SQL 1,283, all in alphabetical order, none missing or repeated; search reaches the last shop** |
| 05:05:16 | P28d intact (P28d tools/6, read-only) | only its 4 known P29/P29a differences; M14, gate live since 19:19:15.725, both triggers, no bypass window, control ACTIVE/DISABLED, 20/20 plans unchanged; 0 of 7 P28d non-routes files changed; staged P28d 9_rollback.sh ad1a30e6 untouched |

## Owner's signed-in checks — `POST_DEPLOY_CHECKLIST.md`

All 12 **PENDING** (not performed).

## Rollback (if needed) — order P29a → P29 → P28d

`bash tools/9_rollback.sh /home/u339720665/sadms_release_backups/pre_p29a_20261023_050432Z --check`, then without `--check` only if
it passes (restores exactly P29; moves the backup to `rolled_back/`).
