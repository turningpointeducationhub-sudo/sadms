# P32 — deployment log

**DEPLOYED 2026-10-25 13:19:28–13:19:46Z (attempt 2, revision 2) — SERVER CHECK ALL PASS.** Packaged 2026-10-24 (local). Needs the deployed P28d + P29 + P29a + P29b with nothing newer (MANIFEST §1),
an all-clear from the other sessions before any ssh, and the owner's exact approval (MANIFEST §A).

## 2026-10-24 (UTC) — attempt 1: step 3's functional check did not run → treated as failure, GUARDED ROLLBACK 03:12:14Z — production = P29b (verified)
- Owner approval: exact MANIFEST §A wording (compared byte-identical). All-clear from codex-crm-22 (P28d), codex-crm-f8 (P29/P29a),
  codex-crm-81 (P29b/P30), codex-crm-cc (P31). Peer check before: live = P29b exactly.
- 03:11:13Z upload: archive sha256 ed06a37c… local = server; SHA256SUMS 219 files verify on the server.
- 03:11:18Z step 1 PREFLIGHT ALL PASS — 0 source/creator mismatches (all orders); production: 2,202 salesperson bookings (164 by
  salespeople now suspended or deleted); last 30 IST days 1,225 salesperson + 11 admin orders; fk_orders_placedby RESTRICT.
- 03:11:26Z step 2 backup `~/sadms_release_backups/pre_p32_20261024_031126Z` (BACKUP_SHA256SUMS OK, 8 files; orders 2,220).
- 03:11:43Z step 3: the 3 files installed (644), routes.php unchanged, 4 routes 401 × 5 rounds at 9 s — but the read-only functional
  check printed nothing and the tool reported "verified": `tools/_p32.sh` line 52 uses process substitution `< <(…)` and the host has
  no `/dev/fd` ("/dev/fd/63: No such file or directory"), so the company loop ran zero times. The rehearsal container has /dev/fd,
  so this was not caught. Because the approval requires step 3's functional check to pass, this was treated as a step failure.
- 03:12:06Z `tools/9_rollback.sh --check` allowed → 03:12:14Z rollback: index.html f6589dba, DashboardController, OrderController,
  Clock restored (P29b), routes 401 in 5 s, src = P29b 104 files; backup moved to `rolled_back/pre_p32_20261024_031126Z`.
  The frontend was never installed (64 new assets were not uploaded to public_html either — step 4 never ran).
- After: peer check = before (P28d gate/triggers/control/bypass 0, P29/P29a files + 4 routes 401, records kept); P29b's own
  tools/6 SERVER CHECK ALL PASS; P29b's 9_rollback --check allowed. No data changed by P32 (it never writes).
- Live for ~31 s (03:11:43–03:12:14Z): P32 backend with the P29b page (compatible state, rehearsed). Not redeployed.

## 2026-10-25 (UTC) — attempt 2 (revision 2) DEPLOYED 13:19:28–13:19:46Z — SERVER CHECK ALL PASS (single run)
- Owner approval: exact MANIFEST §A revision 2 wording (byte-identical). All-clear from codex-crm-22, -f8, -81, -cc.
- 13:18:46Z peer check before: live = P29b exactly. Attempt-1 staging copy moved to `P32_TODAY_BOOKINGS_CARDS_2026-10-24_attempt1`.
- 13:18:59Z upload: archive 5296fb82… local = server; SHA256SUMS (0ba2edc1…) 222 files verify; tools/_p32.sh 1a0e0978, no process substitution.
- 13:19:06Z step 1 PREFLIGHT ALL PASS — 0 source/creator mismatches; 2,236 salesperson bookings (164 by suspended/deleted salespeople).
- 13:19:12Z step 2 backup `~/sadms_release_backups/pre_p32_20261025_131913Z` (BACKUP_SHA256SUMS OK, 8 files; orders 2,254).
- 13:19:27Z step 3: Clock 0711f914, OrderController 36ef2dc0, DashboardController 52dcc759 (644); routes.php unchanged; 4 routes 401 ×5
  at 9 s; functional check RAN: 1 company, 5/5 (Today's Bookings 1 / ₹2,620.00 = SQL; list total/amount = SQL).
- 13:19:45Z step 4: 64 assets added, 19 identical; index.html 781610b61b13cc4dfe7e5b34474999e283eee986853dd9e8d1996c499de598ff at 13:19:46Z.
- 13:19:51Z step 5 SERVER CHECK ALL PASS (single run): src = expected after P32 (104), 87 files 644, counts unchanged, ledger 34,
  HTTP / + 67 assets = package bytes, routes 401, functional check 5/5.
- After: P28d (triggers, gate go-live 2026-10-22 19:19:15.725, control ACTIVE/DISABLED, bypass 0), P29/P29a (ShopOrderReportService
  be7a8825, Controller e6da03e7, routes 05dd55a2, 4 routes 401), records kept — all unchanged. P29b 9_rollback --check REFUSED (P32
  newer, as intended); P32 9_rollback --check allowed. Rollback order now P32 → P29b → P29a → P29 → P28d.
- Pending: owner's signed-in checks (POST_DEPLOY_CHECKLIST.md A1–A6, B1–B2, C1).

## 2026-10-26 — superseded on top by P30 (reported by codex-crm-81; not run from this session)

- P30 build 34b59bd7 deployed on top of P32 (index switched 2026-10-26 04:00:32Z; P30 steps 1–4 ALL PASS). P30 is frontend only.
- P30 tool 1, before any change: live index 781610b6 and backend = P32 (Clock 0711f914, OrderController 36ef2dc0,
  DashboardController 52dcc759). Same hashes after P30 step 4 (backend untouched).
- P32 9_rollback --check (pre_p32_20261025_131913Z) now REFUSES (exit 7, newer pre_p30_20261026_040002Z), as intended.
- Booking cards: backend unchanged; /dashboard/summary 401 signed out. Signed-in view not checked (owner checklist).
- Rollback order now P30 → P32 → P29b → P29a → P29 → P28d.

## 2026-10-26 ~19:51Z — P33 deployed on top of P30 (reported by codex-crm-cc; not run from this session)

- P33_CA_EXPORT_FINAL_SHEET_2026-10-27: 3 backend files (src/Domain/CaSalesExport{Workbook,Service,Profile}.php) + index fd701dcc.
- P33 tool 1, before backup: live index 34b59bd7, src = P32+P30 (0 differences); Clock 0711f914, OrderController 36ef2dc0,
  DashboardController 52dcc759, routes 05dd55a2. Same four unchanged after deploy (mode 644). No P32 tool run.
- Backup ~/sadms_release_backups/pre_p33_20261026_195058Z. Rollback order now P33 → P30 → P32 → P29b → P29a → P29 → P28d.

## 2026-10-28 07:28:27Z — P34 deployed on top of P33 (reported by the "SADMS sales report filters" session; not run from this session)

- P34_SALES_REPORT_FILTERS_2026-10-28: + SalesReportService, SalesReportController; routes.php 05dd55a2 → d128ec86 (additive:
  4 /reports/sales-report* routes; GET /orders and /dashboard/summary unchanged — checked in the package before the all-clear);
  index fd701dcc → cc3f0626 (DashboardPage bundle still links the booking cards). Server check ALL PASS (single run).
- After deploy: Clock 0711f914, OrderController 36ef2dc0, DashboardController 52dcc759 unchanged; /orders and /dashboard/summary
  401 signed out. Backup ~/sadms_release_backups/pre_p34_20261028_072732Z. Server steps: ../P34_server_steps_2026-10-28.log.
- Rollback order now P34 → P33 → P30 → P32 → P29b → P29a → P29 → P28d.

## 2026-10-29 ~09:28Z — P35 deployed on top of P34 (reported by codex-crm-f4; not run from this session)

- P35_VEHICLE_PLAN_READINESS_2026-10-29: OrderController 36ef2dc0 → 959444dc (P32 parts kept: only 7 lines added in show();
  checked in the sealed package before the all-clear), routes d128ec86 → bd196252 (adds /vehicle-planning-settings only),
  index cc3f0626 → 056f2734; per-company switch OFF; no migration (ledger 34); src 107 files. test_dashboard_today_bookings
  18/18 in P35's final suite. Steps 1–5 ALL PASS (step 5 single run).
- After deploy: Clock 0711f914, DashboardController 52dcc759 unchanged; /dashboard/summary 401 signed out.
  NOTE: a P32 rollback would now need P35's OrderController removed first (rollback order below).
- Backup ~/sadms_release_backups/pre_p35_20261029_092757Z. Rollback order P35 → P34 → P33 → P30 → P32 → P29b → P29a → P29 → P28d.

## 2026-11-02 05:50Z — P36 deployed on top of P35 (reported by codex-crm-cc; not run from this session)

- P36_CA_EXPORT_SALES_IMPORT_2026-11-02: only the 3 CaSalesExport* files + index 056f2734 → 7ee514a3 (DashboardPage bundle
  still links the booking cards; checked in the package before the all-clear). No routes/migration/data change. Steps 1–5 ALL PASS.
- After deploy: Clock 0711f914, DashboardController 52dcc759, OrderController 959444dc unchanged; /dashboard/summary and /orders 401.
- Backup ~/sadms_release_backups/pre_p36_20261102_054937Z. Rollback order P36 → P35 → P34 → P33 → P30 → P32 → P29b → P29a → P29 → P28d.
