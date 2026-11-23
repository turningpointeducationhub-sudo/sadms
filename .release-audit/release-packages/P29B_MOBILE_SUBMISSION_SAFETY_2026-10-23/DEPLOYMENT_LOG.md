# P29b — deployment log

## 2026-10-23 (UTC) — DEPLOYED 11:37:13–11:37:41Z — SERVER CHECK ALL PASS (single run, 11:37:59Z)

* Owner approval: exact MANIFEST §A paragraph, confirmed by the owner in-session ("I approve exactly this"). P30 NOT deployed.
* Production all-clear from both other sessions (P28d codex-crm-22, P29/P29a codex-crm-f8) before any access.
* Before (read-only, 11:36:27Z): P28d + P29 + P29a exactly — ShopOrderReportService be7a8825, Controller e6da03e7, routes 05dd55a2,
  OrderService 8973eccf, index.html 18aa5353, src 104, ledger 33; loading-gate triggers present; control ACTIVE / DISABLED; gate go-live
  2026-10-22 19:19:15.725; 0 bypass windows; SO/2026-27/02261, SO/2026-27/02262, RTL742539 present.
* Upload 11:36:39Z: archive sha256 280c30f2… identical local/server; package SHA256SUMS OK on the server (149 files).
* Step 1 11:36:49Z PREFLIGHT ALL PASS. Step 2 11:36:58Z backup `~/sadms_release_backups/pre_p29b_20261023_113658Z` (8 files verified, 7.7 MB;
  orders 2220, order_items 5591, retailers 1296, retailer_addresses 1295, invoices 1996, payments 5, stock_movements 5563, ledger 33).
* Step 3 11:37:13Z M15 d4800232 applied: 2 columns, 4 unique-index columns, 0 rows with a key, existing rows fingerprint-identical,
  triggers present, ledger 34. Peer check after M15: P28d state unchanged.
* Step 4 11:37:26Z backend: OrderService cd5d1019, OrderController ab0ed361, RetailerController c32ba760 (mode 644); routes.php unchanged;
  all checked routes 401 in 5 consecutive rounds 10 s after install.
* Step 5 11:37:41Z frontend: 63 assets added, index.html → f6589dba.
* Step 6 11:37:59Z SERVER CHECK ALL PASS (26 checks: files, src 104, modes, counts unchanged, ledger +1, HTTP bytes for 66 files, routes 401,
  installed code + M15 on the live schema).
* After (11:38:12Z): shop-report files + routes unchanged, 4 report routes 401; P28d triggers / go-live / control / bypass / records unchanged;
  the three records kept. Rollback readiness: P29b `9_rollback.sh --check` → allowed (nothing changed); P29a's guard now refuses (newer
  pre_p29b backup) as intended. Rollback order: P29b → P29a → P29 → P28d.
* No incident. Pending: owner's signed-in checks (POST_DEPLOY_CHECKLIST A1–A3) and the coordinated phone check (B1–B6).

### Note 2026-10-23 19:04Z (local package only, no server action)
The local `SHA256SUMS` listed `DEPLOYMENT_LOG.md`, which changes after deployment; the entry was removed (as in earlier packages).
The shipped files and their checksums are unchanged; the server copy was verified at upload (149 entries, archive 280c30f2…).
