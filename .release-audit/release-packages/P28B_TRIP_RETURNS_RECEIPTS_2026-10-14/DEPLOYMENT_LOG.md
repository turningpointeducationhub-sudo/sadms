# P28b — deployment log (sadms.shop)

**Owner approval (2026-10-18, exact MANIFEST §A wording, revised 2026-10-17):** "I approve deployment of
P28B_TRIP_RETURNS_RECEIPTS_2026-10-14 to sadms.shop. P28A_TRIP_RECONCILIATION_VIEW_2026-10-13 is deployed and accepted with
the two known display defects fixed by this package … Do not change coupgrade.com." coupgrade.com and the CRM untouched.
No production test transaction; no business data changed by the deployment.

| Step | Time (UTC, 2026-10-18) | Result |
|---|---|---|
| Upload | 04:38:45 | `~/release_staging/P28B_TRIP_RETURNS_RECEIPTS_2026-10-14/` (mode 700, umask 077 extraction); 331/331 checksums OK on the server; no `._*` files |
| 1 Preflight (read-only, fresh) | 04:38:54 | ALL PASS — live src/ = deployed P28a state (99 files), each of the 9 baselines matched, index.php 52bb17d4, index.html 40ab1939, 63 new assets / 0 clashes, PHP 8.2, ledger 30, M12 absent; **legacy gate 1: A = 0, B = 0, C = 0** (`LEGACY_OPEN_ACKNOWLEDGED` unset); 0 existing return records; 9 plans DISPATCHED, 1 COMPLETED before go-live |
| 2 Backup | 04:39:05–04:39:14 | `~/sadms_release_backups/pre_p28b_20261018_043905Z/` — **BACKUP_SHA256SUMS 16/16 OK** (re-verified independently), DB dump 5.8 MB gzip-valid, complete ("Dump completed", 68 tables), src 99 PHP files, index.html 40ab1939, schema before M12. Counts: orders 2004, invoices 1780, order_items 5068, payments 5, credit_notes 0, stock_movements 4996, returns 0, delivery_events 14, ledger 30 |
| 3 M12 | 04:39:50 | 5dce5595 applied: table 1 · columns 5 · key 4 · trigger 1 · 0 of 0 records filled · control row (no go-live, ACTIVE, exception DISABLED) · ledger 31 — all as expected |
| 4 Backend | 04:40:03 | 9 files (DeliveryReturnService **46c724a1** … routes.php last), installed = package, mode 644; **go-live 2026-10-18 04:40:03.111**; homepage 200, API 401 unauthenticated |
| 5 Frontend | 04:40:24 | 63 assets added (17 identical), index.html 40ab1939 → **33272093** last; homepage 200 |
| 6 Server check | 04:40:35 | ALL PASS — whole src/ = expected after P28b (99, 0 differences), **all installed files web-readable (0 unreadable)**, no leftovers, index.php unchanged, entry assets present, nothing removed, business counts unchanged, ledger 31, M12 present, go-live recorded, writes ACTIVE, exception DISABLED, **legacy gate 2: A = 0** |
| 7 | after 04:40:35 (before step 8) | **Not run** (exception stays DISABLED) — `status` only: ACTIVE, DISABLED, one control-log entry (go-live by tool 4) |
| 8 Retire rollback tools | 04:41 | dry run: exactly P22_P23 (b477a724…), P26 (fecc46d7…), P28A (eda2d6c1…), problems 0; `--apply`: renamed in place to `9_rollback.sh.retired_by_P28B` (bytes unchanged, hashes re-checked), copies + RETIRED.sha256 in `~/release_staging/_P28B_retired_rollback_tools/` (3/3 OK), notes left; P24, P25, P27 untouched |
| Live probes | 04:41:20 | `/` 200; trip view GET 401, receipts POST 401 (routes registered); `/orders` 401; entry script `assets/index-BDJKO14b.js` 200 |

Step outputs: `deploy_step1_preflight.txt` … `deploy_step8_apply.txt` in this folder.

**Recovery:** recovery mode (`RECOVERY.md`, `tools/7_reconciliation_mode.sh pause-receipts | pause-all`) and fixing forward.
Code rollback `tools/9_rollback.sh ~/sadms_release_backups/pre_p28b_20261018_043905Z` only with ALL_PAUSED and zero P28b
records (refuses otherwise); P22_P23 / P26 / P28A rollback tools are retired.

**Pending (owner, signed in, look only):** `POST_DEPLOY_CHECKLIST.md`. Not performed by Claude: no signed-in UI check, no
receipt, no Complete Plan in production. The 2 attempt lines pending return remain receivable as before.

## Post-deployment checks

| # | Check | Result | By |
|---|---|---|---|
| 2 | Record Receipt on VP/2026-27/00018 (view only, not submitted) | **Opens and lists BHAGAR 2 KG and Khobara anjeer 3 KG as not back** — correct. | Owner, 2026-10-19 |
| — | Product-row status on the same trip | **Display defect:** product rows show green "Accounted" while Pending return is 2 KG / 3 KG. Cause: the badge counted only "outstanding" lines, which exist only once a plan is COMPLETED; VP/00018 is still out. Not a physical-return claim; line rows say "Awaiting return"; no data affected. Fix prepared, not deployed: `work/P28b1_trip_product_status_label/README.md` (frontend only, needs review). | Analysis |
| 8 | Receipt posting and stock effect | **Pending** until a genuine physical return occurs. Not exercised in production. | — |
