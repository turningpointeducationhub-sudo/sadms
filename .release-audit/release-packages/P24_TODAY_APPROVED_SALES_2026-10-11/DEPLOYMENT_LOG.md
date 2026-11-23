# P24 — DEPLOYED 2026-10-11 (UTC) / 2026-10-12 (IST)

The owner gave approval in the exact MANIFEST §10 wording.

**Result: SUCCESS.**
- No rollback was needed.
- No migration, no business data changed, and no production test orders, approvals, payments or deliveries.
- coupgrade.com was not touched.

| Step | UTC | Result |
|---|---|---|
| Read-only comparison (before approval) | 19:4x | 97/97 live `src/*.php` = `EXPECTED_PRODUCTION_SRC.sha256`; `index.html` cd58d40b…; 60 P24 assets absent, 18 present and identical, 0 clashes. PHP is now **8.2.34** (8.2.33 recorded on 7 Oct; host patch update). |
| Upload | 19:55:12 | `~/release_staging/P24_TODAY_APPROVED_SALES_2026-10-11/` (mode 700); 243/243 checksums OK on the server |
| Preflight | 19:55:21 | **ALL PASS**, including the live check that the application's DB connection time zone is UTC |
| Backup | 19:55:31 | `~/sadms_release_backups/pre_p24_20261011_195531Z/` (mode 700): DB dump ("Dump completed", 68 tables, gzip OK), `src.tar.gz`, `replaced_files/…/DashboardController.php` (ab02c1eb…), `index.html.bak_before_p24` (cd58d40b…), public_html checksum list, business counts; BACKUP_SHA256SUMS OK |
| Backend | 19:56:23 | `DashboardController.php` by atomic rename → **174bc0fa…** = package; `php -l` clean; the four dashboard endpoints answer 401 without sign-in |
| Frontend | 19:56:43 | 60 assets added, 18 already identical, none overwritten; `index.html` cd58d40b… → **77d24c99…** |
| Server check | 19:57 | **ALL PASS**: only the one src file changed; no public_html file removed; business counts unchanged (orders 1690, order_items 4209, payments 5, invoices 1461, delivery_collections 1, delivery_events 14, credit_notes 0, refunds 0, retailers 1180, users 26); ledger 30 |
| Anonymous web | 19:57–19:58 | site serves 77d24c99… exactly; `/login` 200; 4 entry assets and **all 78 package assets** 200 with package hashes; `/api/v1/dashboard/{summary,sales-trend,top-performers,my-orders,target-progress}`, `/orders`, `/auth/me` → 401 without sign-in |
| Error logs | 19:58:42 | `~/.logs/error_log_sadms_shop` last written 2026-10-05 07:59 UTC (79 lines, unchanged); no `error_log` written since deployment |

**Not verified by me (needs a signed-in session):** any signed-in screen or figure. Pending owner checks are in `POST_DEPLOY_CHECKLIST.md`.

**Rollback** (if ever needed): `bash tools/9_rollback.sh ~/sadms_release_backups/pre_p24_20261011_195531Z`.
- It restores `index.html` (cd58d40b…) first, then `DashboardController.php` (ab02c1eb…).
- There is no database step; the dump is never restored over newer business data.

The staging copy is kept, mode 700, so the rollback tool is on the server.

Step logs: `evidence/deployment/`.
