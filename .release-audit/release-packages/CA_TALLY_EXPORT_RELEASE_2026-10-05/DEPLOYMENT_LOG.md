# CA / Tally Export release — DEPLOYED 2026-10-04 (UTC)

Owner authorised deployment on 2026-10-04 and accepted that the CA's Tally test import is still pending.

**Result: SUCCESS. No rollback was performed and no business data was changed by the deployment.**

| Step | UTC | Result |
|---|---|---|
| Preflight | 11:39 | package 187/187 checksums OK locally and on the server; live baselines unchanged (4 backend files and `index.html` `58a040ed…` = package); 6 new files absent; frontend: no runtime localhost (only a `.map` fallback string, same as P21), `LoginPage` chunk content = live (owner's undeployed edit excluded); `ca_export_deploy_check.php --phase=pre` all PASS |
| Backup | 11:40:02 | `~/sadms_release_backups/pre_caexport_20261004_114002Z/` (mode 700); `BACKUP_SHA256SUMS` all OK; `gzip -t` OK; 61 tables, dump completed. Not copied to the laptop (real data) |
| Migration 1 | 11:40:32 | `2026_10_04_ca_sales_export_batches.sql` applied |
| Migration 2 | 11:40:33 | `2026_10_05_invoice_issue_snapshots.sql` applied |
| Schema check | 11:40:4x | `--phase=post`: all PASS (types, keys, collations); both migrations recorded in `schema_migrations` |
| Backend | 11:41:11–11:42:05 | 10 files staged, sha256 = package, `php -l` OK on PHP 8.2.33; installed by atomic `mv` 6 s apart; **`OrderService.php` live at 11:41:59** (snapshot capture active); `routes.php` last at 11:42:05 |
| Frontend assets | 11:5x | 125 new assets, none pre-existing, sha256-verified; all 80 non-map JS/CSS served over HTTPS byte-identical; 26 shared assets left untouched |
| Entry point | 11:52:52 | `index.html` `58a040ed…` → `67e03b42…` by atomic rename |

**Verification (no dummy orders, invoices or payments)**
- `/`, `/login`, `/ca-tally-export` and all 4 entry assets return 200. The browser login page has no JS errors, and anonymous `/ca-tally-export` redirects to `/login`.
- **Access control:** unauthenticated, all 6 `/ca-export` routes return 401. A non-admin (DRIVER, existing account, short-lived token, no session row) gets 403 on all 6. Super Admin gets 200.
- **Super Admin UI (headless Chromium):** nav item present; page renders "Preview — 21 columns" with 21 headers; history shows B0001 "File generated"; no JS errors.
- **Preview 2026-09-01..10-04:** 929 invoices, 2220 rows, 188 cancelled excluded (929 + 188 = 1117), 0 blocking errors. Warnings, which are data quality and not faults:
  - GSTIN missing on 928 invoices;
  - HSN missing on 929;
  - address without city/PIN on 916;
  - `LEGACY_NO_BUYER_SNAPSHOT` on 929;
  - `PARTY_CHANGED_AFTER_ISSUE` on 2.
- **Export:** batch **B0001** (2026-10-03, 45 invoices, 144 rows, ₹135,150.00), generated over HTTPS. The download matches the stored sha256 and the header. The file has one sheet "Sales Import" with headers A–U = profile, typed cells, real dates, 0 formulas and Devanagari names intact; each total appears once; 45/45 invoices reconcile. **Status: GENERATED, not marked imported.**
- **Integrity:** deployed backend 10/10 = package. `src/` vs backup differs by exactly the 9 `src` files (plus `scripts/ca_export_deploy_check.php`). `public_html` vs backup: 125 new (= upload list) + `index.html`, 0 removed. 0 PHP errors since deployment.
- **Business data:** invoices 1117, orders 1334, order_items 3209, payments 4, credit notes 0, refunds 0, retailers 1082 — all unchanged. The invoice checksum is unchanged. `audit_logs` +8: 1 = the B0001 generation; 7 = concurrent real admin activity (3 product updates and 6 sales-executive deletions; 2 of the 9 fell before the count) — unrelated to the release.

**Pending**
- **Next real dispatch:** expect exactly one `invoice_issue_snapshots` row, a business date equal to the IST date, and a PDF that matches the snapshot and its export row. Check with `php -- --phase=post --env=../.env --since="2026-10-04 11:41:59" < ../scripts/ca_export_deploy_check.php`, run from `~/domains/sadms.shop/src`.
- **CA test import** (`ca/CA_IMPORT_CHECKLIST.md`). Tally compatibility is not claimed.
- **Staging copy:** `~/release_staging/CA_TALLY_EXPORT_RELEASE_2026-10-05/` remains on the server (mode 700). It contains no business data.
