# P33 deployment log

- 2026-10-27: packaged and rehearsed locally (codex-crm-cc [c73c4e]).
- **DEPLOYED 2026-10-26 19:51:24–19:51:52Z (server clock).** The owner's approval text matched MANIFEST §A exactly. All-clears from codex-crm-22, -f8, -81, -97.
  - Upload archive sha256 458ab06b…; server SHA256SUMS ok (209 files).
  - Step 1 PREFLIGHT ALL PASS (src 104 = P32+P30, CA files = P27, index 34b59bd7, ledger 34, PhpSpreadsheet 5.9.0, PHP 8.2.35).
  - Step 2 backup `~/sadms_release_backups/pre_p33_20261026_195058Z` (verified; 9 saved batches: B1–B6 v2, B7–B9 v3).
  - Step 3: Workbook 4a604295, Service 96f6e85c, Profile 3d988195 installed, routes 05dd55a2 unchanged. The functional check was 6/6 on live data: 3,097 lines, 89,813 cells = prepare(); sums = stored invoices; 9 batches byte-identical; nothing written.
  - Step 4: 65 assets added, 18 identical; index.html → fd701dcc.
  - Step 5 SERVER CHECK ALL PASS (single run); 87 files mode 644; business counts unchanged.
  - After, read-only: Clock 0711f914, OrderController 36ef2dc0, DashboardController 52dcc759, ShopOrderReportService be7a8825, ShopOrderReportController e6da03e7 unchanged; 4 /reports/shop-orders routes 401.
- Rollback order now: **P33 → P30 → P32 → P29b → P29a → P29 → P28d**. P30's guarded rollback refuses while P33's backup is newest. A P30 problem means rolling back P33 first.
- Pending: owner's signed-in checks (POST_DEPLOY_CHECKLIST.md A1–A4, B optional); the CA's real Tally import (C1/C2). No Tally compatibility is claimed.
- Server output: `../P33_server_steps_2026-10-27.log`.
- 2026-10-28 07:28:27Z: P34_SALES_REPORT_FILTERS_2026-10-28 deployed on top of P33 (another session; backup pre_p34_20261028_072732Z). It reports the P33 files 4a604295/96f6e85c/3d988195 unchanged and /ca-export/sales/profile 401. P33's 9_rollback now refuses until P34 is rolled back. Order: P34 → P33 → P30 → P32 → P29b → P29a → P29 → P28d.
- 2026-10-29 ~09:28Z: P35_VEHICLE_PLAN_READINESS_2026-10-29 deployed on top of P34 (codex-crm-f4; steps 1–5 ALL PASS, step 5 once; backup pre_p35_20261029_092757Z; index 056f2734, routes bd196252, src 107, ledger 34). It reports the P33 files 4a604295/96f6e85c/3d988195 unchanged and /ca-export/sales/* 401. Order: **P35 → P34 → P33 → P30 → P32 → P29b → P29a → P29 → P28d**.
- 2026-11-02 05:50Z: P36_CA_EXPORT_SALES_IMPORT_2026-11-02 deployed on top of P35 (codex-crm-cc [c73c4e]; backup pre_p36_20261102_054937Z). It **replaces** the P33 CA files (4a604295/96f6e85c/3d988195 → 1f5e5aa3/78fd3129/76cceffb; profile v5). The saved v4 batches B10–B12 are unchanged. Order: **P36 → P35 → P34 → P33 → …**.
