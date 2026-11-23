# P28c — deployment log (sadms.shop)

**Owner approval (2026-10-20, exact MANIFEST §A wording):** "I approve deployment of P28C_TRIP_SHORTAGES_LOSSES_SIGNOFF_2026-10-19
to sadms.shop on top of the deployed P28b backend and P28b1 frontend: migration M13 … (a7bc7014); the new
TripReconciliationActionsService.php (b3e53ab9); the updated DeliveryReturnService.php (27f2cbb4), OrderService.php (d29e7e1a),
TripStockReconciliationService.php (a784d3b3), TripStockReconciliationController.php (d72a5ea1) and routes.php (9cfeb476); and
the frontend build index.html 107f28e4. … Stop on any failed check. Do not change coupgrade.com or the CRM." With: no production
test orders, receipts, shortages, losses, corrections or sign-offs; legacy cancellation exception stays DISABLED; P28d not started.

coupgrade.com and the CRM untouched. No production test transaction; no business record or setting changed by the deployment.

| Step | Time (UTC, 2026-10-20) | Result |
|---|---|---|
| Upload | 09:42:21 | `~/release_staging/P28C_TRIP_SHORTAGES_LOSSES_SIGNOFF_2026-10-19/` (mode 700, umask 077); **249/249 checksums OK** on the server; no `._*` files |
| 1 Preflight (read-only, fresh) | 09:42:32 | **ALL PASS** — live src/ = deployed P28b (99 files, 0 differences), the 5 baselines matched (DeliveryReturnService 46c724a1, OrderService 715f94fb, TripStock service ca3a1af9, controller 05c85791, routes 41838f6e), new file absent, index.php 52bb17d4, **index.html = P28b1 173bf5e7**, 63 new assets / 0 clashes, **PHP 8.2.34** (8.2.x required), php -l clean ×6, ledger 31 (M12, no M13), P28c tables absent, 7 movement types, trigger rights, control 2026-10-18 04:40:03.111 / ACTIVE / DISABLED; WRITTEN_OFF 0, return records 0, expected-back rows 0, trips completed under P28b 0 |
| 2 Backup | 09:42:42–51 | `~/sadms_release_backups/pre_p28c_20261020_094242Z/` — **BACKUP_SHA256SUMS 13/13 OK (re-verified independently)**, db_full.sql.gz gzip-valid and complete ("Dump completed", 71 tables), src.tar.gz 99 PHP files, schema before M13, index.html 173bf5e7, the 5 replaced files (OrderService 715f94fb …), public_html hash list, counts, control row |
| 3 M13 | 09:43:25 | a7bc7014 applied: new tables 6 · new columns 4 · RETURN_CORRECTION 1 · triggers trg_drr_source_id, trg_drr_loss_needs_shortage · return records 0 (shortage set on 0) · **ledger 32** — exactly as EXPECTED |
| 4 Backend | 09:43:36 | 6 files: TripReconciliationActionsService (new) → DeliveryReturnService → OrderService → TripStock service → controller → **routes.php last**; installed = package, mode 644 |
| 5 Frontend | 09:43:51 | 63 assets added (17 identical); index.html 173bf5e7 → **107f28e4** last; homepage 200 |
| 6 Server check | 09:44:04 | **ALL PASS** — 6 installed = package; whole src/ = expected after P28c (100 files, 0 differences); **87 files mode 644, unreadable 0**; no leftovers; index.php unchanged; nothing removed; business counts unchanged (orders 2096, invoices 1864, order_items 5314, payments 5, credit_notes 0, stock_movements 5219, returns 0, expected-back 0); ledger 31 → 32; M13 present; control row unchanged; **HTTP / 200 = 107f28e4; entry files + 65 new assets 200 with the package's bytes (0 failures)**; new P28c route 401 without sign-in |
| 7 | 09:44:16 | **status only**: go-live 2026-10-18 04:40:03.111, writes ACTIVE, legacy exception DISABLED, one log entry (P28b go-live). Nothing changed |
| 8 Retire rollback tool | 09:44:28 | dry run: exactly `P28B_TRIP_RETURNS_RECEIPTS_2026-10-14/tools/9_rollback.sh` (4be79a81…), problems 0; `--apply`: renamed in place to `9_rollback.sh.retired_by_P28C` (bytes unchanged, 4be79a81), copy + RETIRED.sha256 in `~/release_staging/_P28C_retired_rollback_tools/` (1/1 OK). P24, P25, P27 tools untouched; P22_P23 / P26 / P28A already retired by P28b |
| Live probes | ~09:45 | `/` 200; `/api/v1/orders` 401; trip view GET 401; sign-off POST 401; no error log written since the backup. P28b1 `9_rollback_frontend.sh` now refuses by its own guard (live index is neither P28b1's nor P28b's) |

Step outputs: `deploy_step1_preflight.txt` … `deploy_step8_apply.txt`, `deploy_step2_backup_verify.txt`, `deploy_live_probes.txt`.

**No incident.** Rollback not needed.

**Recovery:** `RECOVERY.md` — recovery mode (`tools/7_reconciliation_mode.sh pause-receipts | pause-all`) and fixing forward.
`tools/9_rollback.sh ~/sadms_release_backups/pre_p28c_20261020_094242Z` (and `9b_rollback_m13.sh`) only with ALL_PAUSED and
**zero P28c records** — they refuse otherwise. Once any P28c record exists: recovery mode + fix forward only.

**Pending (owner, signed in, look only):** `POST_DEPLOY_CHECKLIST.md`. Not performed by Claude: no signed-in UI check and no
order, receipt, shortage, loss, decision, recovery, correction, sign-off or reopen in production.
Still pending from P28b: genuine receipt posting and its stock effect (when a real return happens). From P28b1: Resolved
tooltip, print and Excel checks (now covered by this checklist's items 3 and 5).

## Post-deployment checks (owner, look only)
| # | Check | Result | By |
|---|---|---|---|
| 1 | Receive Rejected Return: only Restock / Damaged (held); shortage hint | **Passed (desktop)** — owner confirmed Restock and Damaged (held) offered, no Write Off. Wording defect found: the dialog introduction still says "resolved without returning (written off)" — tracked in `../ISSUE_P28C_STALE_WRITE_OFF_WORDING_2026-10-20.md` (correction prepared locally, not deployed) | Owner, 2026-10-20 |
| 2 | VP/2026-27/00018 (still out): no Declare / Sign off; new columns; commercial panel | **Partly passed (desktop)** — owner confirmed the new reconciliation columns and the separate commercial panel are visible; absence of Declare / Sign off not separately confirmed | Owner, 2026-10-20 |
| 3 | Completed P28b trip: Sign off shown, disabled with reasons (do not press) | Pending — likely none yet (0 trips completed under P28b) | — |
| 4 | Legacy trip label, no Sign off | Pending | — |
| 5a | Print / Save PDF (VP/00018) | **Checked from the owner's PDF** (`Desktop/SFA · Distribution Management-1.pdf`, sha256 2a9db3bb…, 1 A4 landscape page, printed 20 Oct 2026 21:42 IST): header and every quantity = live data (read-only service call); Lost (approved) 0 · Net lost 0 · Missing 0 · Awaiting return 2.00 / 3.00 KG; line state "Awaiting return"; no clipping; no "Accounted" status label. Notes: the print has no commercial section (screen only); the Resolved note still says "accounted for … or written off" (issue D2); the print lacks "Recovered after loss" / damaged-split columns (issue D3, zero here) | Claude, 2026-10-20 |
| 5b | Excel wording; History sheet | Pending | — |
| 6 | Phone product cards: Lost / Missing / Awaiting return | Pending | — |
| P28b 8 | Genuine receipt posting and stock effect | Pending until a real physical return | — |
