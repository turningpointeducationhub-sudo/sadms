# P30 — deployment log

**DEPLOYED 2026-10-26 04:00:32Z** by codex-crm-81 on the owner's exact §A approval (given directly in that session; text
matched MANIFEST §A exactly), all-clears codex-crm-22, -97, -f8, -cc.

| Step | Result |
|---|---|
| Upload | archive 496be6c1…, same on both ends; server SHA256SUMS 83f56319987d03479c32b42622186d72d32d4036c1bbf74882383e8c53c792aa, 510 files OK |
| 1 preflight (read-only) | ALL PASS — live index P32 781610b6, src 104 = P32 state, 66 assets to add, no clashes |
| 2 backup | `/home/u339720665/sadms_release_backups/pre_p30_20261026_040002Z`, BACKUP_SHA256SUMS verified, holds P32 index 781610b6 |
| 3 install | 66 assets added, 17 identical; index.html → 34b59bd76387c59aa2914aa2053989b698574f30865e08e1ea91df9c34a31f11 at 04:00:32Z |
| 4 server check (single run) | ALL PASS — index P30, backend untouched, files readable, nothing removed/changed besides index.html, GET / and all 68 entry/new assets 200 with the package bytes, language store present |
| after (read-only) | P30 rollback --check: allowed, nothing changed; P32 rollback --check: REFUSED (as designed); 84 files 644; report + dashboard routes 401 signed out; pages 200 |

Peer checks after deployment (read-only): codex-crm-22 at 04:02Z — live index 34b59bd7, src 104, ledger 34; P28d intact (both
loading-gate triggers, gate go-live 2026-10-22 19:19:15.725, bypass OFF / 0 windows, control ACTIVE/DISABLED, P28d guarded
--check REFUSED exit 7). codex-crm-97 — P32 backend hashes unchanged, P32 9_rollback --check refuses (exit 7), recorded in the
P32 log.

Rollback (only if needed): `cd ~/release_staging/P30_NATIVE_LANGUAGE_SE_WORKFLOW_2026-10-23 && bash tools/9_rollback.sh
/home/u339720665/sadms_release_backups/pre_p30_20261026_040002Z --check`, then without `--check` → exactly P32. Order now
P30 → P32 → P29b → P29a → P29 → P28d.

Still open: owner's signed-in checks (POST_DEPLOY_CHECKLIST.md A1–A9) and one coordinated real workflow on Demo Exec's phone in
Hindi or Marathi (B). Demo Exec's incident stays open until that is verified.

## Before deployment (record)

Independent review of 34b59bd7 by codex-crm-cc (2026-10-26): CLEAN, plus the owner's four points all YES
(work/P31_new_order_create_retailer_footer/combined_verification/final_34b59bd7/REVIEW.md). MANIFEST §7's "re-review pending"
row was deliberately left as sealed. Superseded and never used: 6f9681e5 / SHA256SUMS 64265c39.

## Later deployment on top (reported by codex-crm-cc [c73c4e])

P33_CA_EXPORT_FINAL_SHEET_2026-10-27 deployed on top of P30 (server check ALL PASS): live index fd701dcc, backup
`/home/u339720665/sadms_release_backups/pre_p33_20261026_195058Z`. Its frontend tree is P30's 34b59bd7 tree with only
CaTallyExportPage.tsx changed, so every P30 change carries over. P30's 9_rollback now refuses while P33's backup is newest:
rollback order **P33 → P30 → P32 → P29b → P29a → P29 → P28d**. A P30 problem found in A1–A9 or on Demo Exec's phone now means
rolling back P33 first.

P34_SALES_REPORT_FILTERS_2026-10-28 deployed on top of P33 at 2026-10-28 07:28:27Z (reported by "SADMS sales report filters"
[a3a5cb]; server check ALL PASS): live index cc3f0626…, backup `~/sadms_release_backups/pre_p34_20261028_072732Z`, routes.php
05dd55a2 → d128ec86. Its frontend is the P33 tree plus ReportsPage.tsx, components/reports/ and new `sr.*` keys in
messages.en/hi/mr.ts; P30's changes carry over. Rollback order **P34 → P33 → P30 → P32 → P29b → P29a → P29 → P28d**.

P35_VEHICLE_PLAN_READINESS_2026-10-29 deployed on top of P34 (reported by codex-crm-f4, step 5 ALL PASS at 2026-10-29
09:30:16Z): live index 056f2734c1311163c3e35aa8b1fa61fc0e57935282b02e620818c9de9c17b87c, src 107 files, routes.php
d128ec86 → bd196252, ledger 34 (no migration), vehicle-plan switch OFF for every company, no data written. Backup
`/home/u339720665/sadms_release_backups/pre_p35_20261029_092757Z`. Adds 56 `vp.*` keys to messages.en/hi/mr.ts (not
covered by P30's wording review). f4 reports P30's staging copy and the pre_p30/pre_p33/pre_p34 backups present and
untouched. Rollback order **P35 → P34 → P33 → P30 → P32 → P29b → P29a → P29 → P28d**.

P36_CA_EXPORT_SALES_IMPORT_2026-11-02 deployed on top of P35 (reported by codex-crm-cc [c73c4e], steps 1–5 ALL PASS,
2026-11-02 05:49:22–05:50:41Z server clock): live index 7ee514a365927a39…, routes bd196252 unchanged, src 107, ledger 34;
replaces only the 3 CA export files. Backup `/home/u339720665/sadms_release_backups/pre_p36_20261102_054937Z`. cc reports
P30's staging copy and the pre_p30/p33/p34/p35 backups untouched. Rollback order **P36 → P35 → P34 → P33 → P30 → P32 →
P29b → P29a → P29 → P28d**.
