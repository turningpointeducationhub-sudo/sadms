# CA / Tally Export release — deployment package

**Technical verification complete — CA test import pending — deployment not authorised.**

Paths below are relative to this folder, and the server app root is `~/domains/sadms.shop`. Verify integrity with `shasum -a 256 -c SHA256SUMS`.

## 1. What ships

### Backend: 10 files (app-root-relative paths in `backend/files/`)
| File | Kind | sha256 |
|---|---|---|
| `src/Domain/CaSalesExportProfile.php` | new | `6b513f51bb34cfb8d429be9d179c1fb204650003131459dbfa2e4b9346b2b8ea` |
| `src/Domain/CaSalesExportService.php` | new | `31ab20fc86e32326f236f93372f16e6768d69ee380c23d3c67cd485c446d92c9` |
| `src/Domain/CaSalesExportWorkbook.php` | new | `f0672ab0c739a17e4e1485890b14411d92a3bd84e523bbebb9ed7e5e831c9a52` |
| `src/Domain/InvoiceIssueSnapshot.php` | new | `e7859540f2662cc354b35da44d54d2a27178928873e4e3c850db85986d90d2d6` |
| `src/Http/Controllers/CaSalesExportController.php` | new | `25b6108bc54300e299595b5b556d8db64e93c01ab0de80b1ffec577b9bc934e0` |
| `scripts/ca_export_deploy_check.php` | new (read-only tool, outside `public_html`) | `364bdf05a27b04c301afa31b6b5960652aed582f7dbab7b2a97d5a5141512038` |
| `src/Domain/OrderService.php` | changed | `d311085fcf80c5d3b171ec242db961def19a021fe7879075377c6ab60f909fd8` |
| `src/Http/Controllers/DocumentController.php` | changed | `1d17c2bc7293275c8d498ec494417b646872750dced5ed7345a68ce50def2e62` |
| `src/Domain/DocumentBuilder.php` | changed | `b0f2661cf0e0b6c7a2ad251828c13a6b4e155d64b90e56d4fbad76763db58488` |
| `src/routes.php` | changed | `9836e93c91eef6a6f2caf5c2cd4f75ad4498a3586339cc33cfc37572c74d046d` |

**Live baselines of the 4 changed files** (fetched read-only from production on 2026-10-04) are in `backend/baseline_prod_2026-10-04/`, with the exact differences in `backend/patches/*.diff`:

| File | Live sha256 | Diff |
|---|---|---|
| `OrderService.php` | `853f1b41…` | +15 lines |
| `DocumentController.php` | `a80d4a07…` | +5 lines |
| `DocumentBuilder.php` | `d753e90d…` | 4 lines |
| `routes.php` | `f891d32c…` (= P21) | +12 lines |

Each diff contains **only** this release's changes, so copying the whole files is safe *for this baseline*. The six new files are absent on production. Production already has PhpSpreadsheet (`vendor/phpoffice`), which the export uses.

Two comments say "local build … not deployed": one in `routes.php` and one in the web app's `App.tsx`. They are cosmetic and were left unchanged so the shipped files stay byte-identical to the tested ones.

### Frontend: full build in `frontend/dist/` (152 files)
- **`index.html`** `67e03b42dd85f440074f52addb4c5d72ce2b102912ea0302324c4545752cb0c7`, entry `assets/index-DW91i7BN.js` + `assets/index-BJ_ILgYF.css`. Live `index.html` is `58a040ed…`.
- **Upload:** the 125 new asset names in `frontend/UPLOAD_LIST_new_assets.txt`. None exist on the server (checked 2026-10-04).
- **Already on the server:** the 26 names in `frontend/ALREADY_ON_SERVER_not_uploaded.txt`. They are byte-identical for JS/CSS. Do **not** upload or overwrite them.
- **Built from:** live source + this release only, with `VITE_API_URL=https://sadms.shop/api/v1` and project Vite 6.4.3. See §6 for the proof, and `frontend/release_source_vs_live_source.diff` for the 3 changed source files (`App.tsx`, `AppShell.tsx`, new `CaTallyExportPage.tsx`).
- **Deliberately excluded:** the owner's undeployed `LoginPage.tsx` edit in the working tree (`9b22c21d…`). The deployed version (`aa38bfb7…`) was used.

### Migrations: production-pending only, in this order
| # | File | sha256 | Creates |
|---|---|---|---|
| 1 | `migrations/1_2026_10_04_ca_sales_export_batches.sql` | `8a1e8aee…` | `ca_export_batches`, `ca_export_batch_invoices` |
| 2 | `migrations/2_2026_10_05_invoice_issue_snapshots.sql` | `d5b14b91…` | `invoice_issue_snapshots` |

- **Production state (2026-10-04):** none of the three tables exists, and neither file is in `schema_migrations`.
- **Already on production:** every earlier migration. The 12 applied in the rehearsal container were only there to rebuild production's structure locally. **Do not replay them.**
- **Re-runnable:** both files are additive `CREATE TABLE IF NOT EXISTS`; running one again is a no-op that keeps rows.
- **`*.ROLLBACK.sql`** files are non-destructive guidance and drop nothing.

### Also included
- `ca/SYNTHETIC_SAMPLE_CA_Sales_Export_21col.xlsx` (`e37b8e25…`) and `ca/CA_IMPORT_CHECKLIST.md`, for the CA.
- `checks/DEPLOY_CHECKS.sql`: manual SQL equivalents. The primary check is `scripts/ca_export_deploy_check.php`.
- `tools/backup_before_release.sh` and `tools/apply_migration.sh`: server helpers, both exercised end to end on local MariaDB 11.8.9 (§7).
- `evidence/`: backend regression log, frontend release-tree test log, frontend build log.

## 2. Ordering rules
- **Both migrations before any new PHP.** The new `OrderService.php` writes an `invoice_issue_snapshots` row inside every dispatch. Without the table, **every dispatch fails and rolls back.**
- **Backend before frontend.** The new screen calls the new routes. The old frontend never calls them, so it keeps working throughout.
- **Within the backend:** new classes first, then `DocumentBuilder.php` and `DocumentController.php`, then `OrderService.php`, then `routes.php` **last**. Install each by staged copy plus atomic `mv`, at least 5 s apart (opcache revalidates every 2 s).
- **`index.html` last.** Upload new assets first, never overwrite existing ones, then rename `index.html` in atomically.

## 3. Procedure (only after the CA test import passes and the owner authorises)
Copy this package to the server, e.g. to `~/release_staging/CA_TALLY_EXPORT_RELEASE_2026-10-05/`, and `cd` there.
1. **Integrity:** `sha256sum -c SHA256SUMS` must show all OK.
2. **Preflight (read-only):** `cd ~/domains/sadms.shop/src && php -- --phase=pre --env=../.env < ~/release_staging/CA_TALLY_EXPORT_RELEASE_2026-10-05/backend/files/scripts/ca_export_deploy_check.php`. **Stop on any FAIL.**
3. **Baseline check:** `sha256sum ~/domains/sadms.shop/<file>` for each of the 4 changed files must equal the live baselines in §1, and `index.html` must be `58a040ed…`. **If any differs, stop:** production changed since packaging and the package must be rebuilt.
4. **Backup:** `bash tools/backup_before_release.sh` creates `~/sadms_release_backups/pre_caexport_<UTC>/` (mode 700). It contains:
   - a full DB dump, checked with `gzip -t`;
   - a `src/` tarball;
   - the 4 files to be replaced;
   - `index.html`;
   - a `public_html` sha256 manifest;
   - `BACKUP_SHA256SUMS`.

   Record the printed path, and keep a copy of the dump off the server.
5. **Migrations:** `bash tools/apply_migration.sh migrations/1_2026_10_04_ca_sales_export_batches.sql`, then `… migrations/2_2026_10_05_invoice_issue_snapshots.sql`. Credentials are read from `.env` and never printed.
6. **Schema verification:** rerun step 2 with `--phase=post`. All three tables must be compatible and collations must match. **Stop on any FAIL** (the old code ignores the new tables, so stopping here is safe). Then record the ledger with the `INSERT IGNORE` in `checks/DEPLOY_CHECKS.sql` section B7.
7. **Backend:** stage the 10 files, check their sha256 against §1 and run `php -l` on each. Install them in the §2 order, put `scripts/ca_export_deploy_check.php` under `~/domains/sadms.shop/scripts/`, and **record the activation time (UTC)**.
8. **Frontend:** upload the 125 files in `UPLOAD_LIST_new_assets.txt` into `public_html/` without overwriting anything. Check that each returns HTTP 200 with the correct content type. Then put `index.html` in place by atomic rename. Finally, check `/`, `/login` and every asset referenced by the live `index.html` return 200, per the SADMS Vite deploy rules.

## 4. Post-deployment checks (read-only; **no test orders, invoices, payments or export batches in production**)
- **Files:** deployed sha256 of the 10 backend files and `index.html` equal §1. `src/` differs from the backup tarball by exactly those 10 files.
- **Routes registered:** unauthenticated `GET /api/v1/ca-export/sales/profile` returns **401**. An existing non-admin account (never create one) returns **403**.
- **Screen:** sign in as Super Admin, open **CA / Tally Export** and preview a recent range. It should show 21 columns. Older invoices show `LEGACY_NO_BUYER_SNAPSHOT`; no `LEGACY_TIMESTAMP_NOT_UTC` is expected, given the 1117/1117 preflight result. Preview writes nothing; generate a batch only when the admin genuinely needs a file for the CA.
- **Issuance (next real dispatch only):** run `php -- --phase=post --since="<activation UTC>" …` as in step 2. Expect no invoice since activation without a snapshot, and every snapshot date equal to the IST date of its `invoice_date`. `DEPLOY_CHECKS.sql` C1 shows the row.
- **PDF / Excel consistency:** open that real invoice's PDF. Buyer name, GSTIN, address line 1, city/PIN and date must match the snapshot. Its preview row in the export must show the same values. Reprint one older invoice: it must look exactly as before.
- **Logs:** no new PHP errors around dispatch, documents or `/ca-export`.

## 5. Rollback (data-preserving)
**Never drop or empty `invoice_issue_snapshots`, `ca_export_batches` or `ca_export_batch_invoices`.** The snapshots are the record of what each invoice was issued with, and the batches hold the exact files given to the CA. No rollback needs a schema change, because the old code ignores these tables.

| Problem | Action | Effect |
|---|---|---|
| Frontend only | Restore `index.html` from the backup (`58a040ed…`); its assets are still on the server | Export screen disappears; nothing else changes |
| Export screen / API only | Restore the backup `routes.php` (removes the 6 `/ca-export` routes); leave everything else | Batches stay stored and downloadable again on re-release; issuance and PDFs unaffected |
| Dispatch failing because of snapshot capture | Restore **only** the backup `OrderService.php`; keep `DocumentController.php`, `DocumentBuilder.php`, `InvoiceIssueSnapshot.php` | **Degraded operation (see below)** |
| Read path broken (PDF/document errors) | Last resort: full code restore of the 10 files, `routes.php` first, and the 6 new files removed after it. First run `DEPLOY_CHECKS.sql` section D and archive the listed invoices' PDFs | See below |

**Degraded behaviour while the old `OrderService.php` runs**, for each invoice dispatched in that interval:
- **No buyer snapshot** is captured. The invoice is permanently "legacy": its PDF and export use the current retailer record and it is flagged `LEGACY_NO_BUYER_SNAPSHOT`. It cannot be honestly backfilled.
- **`invoice_date` goes back to the database session default.** Production's session is UTC (verified), so the value stays UTC in practice, but it is no longer guaranteed by code.

Record the UTC start and end of the interval. Afterwards, `DEPLOY_CHECKS.sql` section E (`@degraded_from` / `@degraded_to`) lists every affected invoice; keep that list with the release record.

**After a full code restore,** invoices issued with a snapshot reprint with the **live** retailer details and the **UTC** date (old code). Those whose retailer or address changed, or that were issued between 00:00 and 05:30 IST, will no longer match their original PDF or CA export row. Section D lists them; archive their PDFs before restoring. The snapshot rows themselves stay intact.

## 6. Frontend build proof
1. **Reproduced the live build.** Current web source minus this release's 3 frontend changes, with the deployed `LoginPage.tsx` (`aa38bfb7…`, from the P21 build tree), built with `VITE_API_URL=https://sadms.shop/api/v1`. Result: `index.html` = live `58a040ed…`, and **all 78 non-map files byte-identical** to the live P21 build.
2. **Found what a plain local build would ship.** The working-tree `LoginPage.tsx` (`9b22c21d…`, the owner's undeployed edit) is the only source difference from live, besides this release. A plain local build would therefore ship it, and so would the dev `.env` (`localhost:4000`). Both are excluded from this package.
3. **Built the release** from that reproduced source plus only `App.tsx`, `AppShell.tsx` and `CaTallyExportPage.tsx`. Source maps hold relative paths only.
   - Chunks whose content changed beyond the new page come from Vite re-splitting shared icon and dialog modules and from Tailwind CSS, caused by the new page's imports. This was confirmed by the source-tree diff, which contains only the 3 files.
4. **Release tree checks:** `tsc` clean and **81 files / 903 tests passed** (`evidence/frontend_release_tree_vitest.log`).

## 7. Verification summary
**Backend**
- Full regression, local PHP 8.5 + MySQL 9.7: **77 files, 1584 assertions, 0 failed** (`evidence/backend_full_regression_2026-10-05.log`).
- Re-run after the final export-only edit: CA export 42/42, invoice timestamp 10/10, document history 19/19.

**Production stack** (local MariaDB 11.8.9 container built from production's schema dump + every migration up to now; PHP 8.2.33 image)
- All migrations apply, and both new ones are re-runnable.
- The 3 affected suites pass: 42 / 10 / 19.
- `php -l` is clean on all 10 backend files.
- `ca_export_deploy_check.php --phase=post` passes.
- `apply_migration.sh` works (applies both, re-run no-op, refuses other files), and `backup_before_release.sh` works (mode 700, checksums verify, no credentials file left).

**Production read-only preflight (2026-10-04)**, run over SSH via stdin with the app's own `.env`; no files written, SELECT/SHOW only:
- MariaDB 11.8.9 and PHP 8.2.33. The effective connection time zone is UTC.
- 1117 / 1117 legacy invoices fall within 0–1 s of their UTC `dispatched_at`, with no IST-stored rows.
- 0 invoices were issued between 00:00 and 05:30 IST.
- All involved tables are InnoDB / `utf8mb4_unicode_ci`, and the required columns and types are present.
- `max_allowed_packet` is 1 GB, and the DB user has full privileges on its schema.
- The 3 new tables are absent and neither migration is in the ledger: expected, "not applied yet".

**CA test import:** pending, and Tally compatibility is not claimed.
