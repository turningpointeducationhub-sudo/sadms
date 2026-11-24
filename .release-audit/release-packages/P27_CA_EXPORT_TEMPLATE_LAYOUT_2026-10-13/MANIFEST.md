# P27 — CA / Tally export: the CA's full template column layout (44 columns A..AR)

**Status: DEPLOYED 2026-10-13 07:04–07:05 UTC on the owner's authorisation — see `DEPLOYMENT_LOG.md`.** Prepared 2026-10-13. Scope: **sadms.shop only.**
Deploy only on the owner's explicit approval (§A). coupgrade.com and the CRM are out of scope.

| Layer | Change |
|---|---|
| Backend | 3 files (`backend/DEPLOY_FILES.sha256`): `src/Domain/CaSalesExportProfile.php` (fa7b6209…), `src/Domain/CaSalesExportWorkbook.php` (f91c3f31…), `src/Domain/CaSalesExportService.php` (90b788fe…) |
| Frontend | 1 source file (`frontend/src_patches/CaTallyExportPage.tsx.diff`) → build `index.html` **0d0b13e4…**, 60 new assets (`frontend/NEW_ASSETS.txt`), 18 identical to live |
| Database | **no migration, no data change.** `ca_export_batches.profile_version` is VARCHAR(60); the new version is 52 characters |

Baseline: production after P26 (deployed 2026-10-12) — `src/` = `backend/EXPECTED_PRODUCTION_SRC.sha256` (97 files: P24
with P25's two and P26's five files at their deployed hashes), `public_html/index.php` 52bb17d4… (P25), `index.html`
**8d4902b0…**. The three replaced files are still at their CA-export-release hashes (6b513f51…, f0672ab0…, 31ab20fc…).
Built in `.release-audit/work/P27_ca_export_template_layout/tree` (copy of the P26 tree). Nothing in production was
accessed while preparing this package.

**Not included:** the undeployed GST-rounding package (`GST_ROUNDING_EXPORT_WARNING_RELEASE_2026-10-07`: `Gst.php`,
the `RATE_DIFFERS_FROM_CURRENT_PRODUCT` warning). `Gst.php` is not touched; `CaSalesExportService.php` here is the
live file plus the two P27 edits only (`backend/patches/CaSalesExportService.php.diff`).

## 1. What changes

* New batches use the layout of the CA's `SALES IMPORT (2).csv`: sheet "Sales Import", 44 columns — 35 named
  (A..AI, exact spelling incl. "P.O. Ddate") and 9 unnamed (AJ..AR). Sample transactions and the 1..44 footer of the
  CSV are not part of it.
* The 21 existing fields keep their values, cell types, number formats, row order and first-row-only invoice totals
  and round-off, and move to their template positions: A GSTIN, B Party Name, D Add1, G City, H Pin_Code,
  K Invoice Number, L Invoice date, M Total Invoice Value, T stock item name, U Stock Item Gst Rate, V Qty, W Unit,
  X Item Rate, Z Taxable Value, AB IGST Rate, AC IGST Amt, AD CGST Rate, AE CGST Amt, AF SGST Rate, AG SGST Amt,
  AH Rounded off.
* The 23 other columns (C, E, F, I, J, N–S, Y, AA, AI, AJ–AR) never hold a value — not even where SADMS has related
  data (HSN, discount, party code). Enforced twice: the service sets them to null and the writer never writes them.
* **AJ..AR:** no header cell and no value; each has a column definition (width 8.43, Excel's standard width) so the
  file itself declares the template's 44 columns. PhpSpreadsheet then writes the sheet extent as A1:AR<n> by its own
  calculation — no data is added to force it. Readers that report only populated columns may still show A..AI.
* The preview and the "column sources" table show the same 44-column profile the writer uses (one definition,
  `CaSalesExportProfile`), with blank and unnamed columns marked.
* Profile version `ca-sales-v2;cols=21;inv=first_row` → **`ca-sales-v3;cols=44;layout=ca-template;inv=first_row`**,
  stored with every new batch.
* `CESS_NOT_EXPORTABLE` keeps its code and blocking severity; only its message now says the Cess Amount column is left
  empty (the old text said there was no cess column).

**Unchanged:** filters, validation rules, overlap warning and acknowledgement, exclusion of blocked invoices, batch
numbering, history, CA-confirmation, permissions (Super Admin only), GST calculations, invoice eligibility and all
accounting data. **Saved batches** (B0001–B0006 in production) are served from their stored bytes and keep their
version; they are never regenerated.

## 2. Tests

| | Result | Evidence |
|---|---|---|
| `test_ca_sales_export.php` on P27 | **45 passed, 1 failed** — MySQL 9.7, MariaDB 11.8.9, PHP 8.2.33 + MariaDB 11.8.9 | `evidence/ca_export_test_P27_*.log` |
| same suite on unchanged P26 (production code) | **42 passed, 1 failed** — same three environments | `evidence/ca_export_test_P26_*.log` |
| — the 1 failure (both) | **Known, not caused by P27, kept visible:** "rate mismatch: line saved at 18% while the product is now 5% gets a non-blocking warning…" → `one warning on INV-1: expected 1, got 0`. The test block is byte-identical in both trees (sha256 b9250f83…); it expects `RATE_DIFFERS_FROM_CURRENT_PRODUCT`, which exists only in the undeployed GST package (0 occurrences in P26 and P27). It passes only if that package is approved and deployed. | `evidence/known_failure_rate_mismatch_P26_vs_P27.txt` |
| New/changed assertions | 44 headers A..AR exact; template numbers 1..44; 21 fields at their positions with the same type; 23 blank columns null on every row although the fixture has HSN and discounts; workbook: no cell in any blank column, AJ..AR defined (width 8.43) with no cell, data extent A..AI, declared extent A..AR; preview profile = generator profile; v1 (22-col) and v2 (21-col) batches re-download byte-identical with their own versions; new batch = v3 | `tests_not_deployed/backend/test_ca_sales_export.php(.diff)` |
| Real batch B0006 (local only) | **8/8**: 1,895 rows; 39,795 cells equal to their mapped destination (value, cell type, number format, quote prefix); 23 blank columns empty; 823 invoices, total 2,151,681.46, taxable 2,151,677.50, CGST/SGST 6.03, round-off −8.10, zeros, Devanagari text unchanged; B0006 stored as a v2 batch re-downloads byte-identical (b07d241b…); the next batch is v3 | `evidence/verify_b0006_relayout.log`, `tests_not_deployed/local_tools/verify_b0006_relayout.php` |
| Frontend | CA page tests 9/9; full vitest **933/933**; `tsc` clean (frontend files unchanged since that run; same build output) | `tests_not_deployed/frontend/` |
| Build | `VITE_API_URL=https://sadms.shop/api/v1`; the API address is in the 7 chunks that call the API; no `localhost:4000` in any uploaded file (only in a source map, not uploaded); `localhost` appears only as a library URL fallback in two chunks identical to live. Unmodified P26 tree rebuilds byte-for-byte to live 8d4902b0… → build environment = production's. Only frontend source difference from production: `CaTallyExportPage.tsx` (+ its test); package files, lock file, vite config identical; main-tree local edits not used | `evidence/frontend_*.log` |
| Deployment rehearsal (PHP 8.2.33 container, production layout after P26, synthetic DB clone with a saved v2 batch) | preflight ALL PASS (60 new assets, 0 clashes); frontend-before-backend refused; backup → backend → second install refused → frontend → server check ALL PASS; a tampered saved batch makes step 6 and step 1 FAIL; rollback restored 8d4902b0… and the three baseline hashes, code generated v2 again; redeploy ALL PASS | `evidence/rehearsal_P27.log` |

Rehearsal finding fixed before packaging: the PHP blocks of steps 1 and 6 printed a FAIL line without making the
summary fail (the same pattern exists in the P26 scripts, which are already used and were not changed). P27's
steps 1 and 6 now end with "FAILED" on any FAIL line; rehearsed.

## 3. Deployment (owner approval required)

Upload this folder to `~/release_staging/`, then on the server. Avoid using CA / Tally Export during steps 4–5 (about
a minute):

1. `bash tools/1_preflight_readonly.sh` — all PASS (also INFO: saved batches per profile version).
2. `bash tools/2_backup_before_release.sh` → note the backup directory. Includes the full DB dump, `src`, `index.html`,
   the three replaced files and a fingerprint of every saved CA batch (`ca_batches_before.tsv`).
3. *(no step 3: no migration)*
4. `bash tools/4_install_backend.sh` — verifies the three live files are the baseline, stages and `php -l` checks all
   three, then renames them in back to back (Profile, Workbook, Service).
5. `bash tools/5_install_frontend.sh` — refuses unless step 4 is installed and live `index.html` is 8d4902b0…; assets
   first, `index.html` last.
6. `bash tools/6_post_deploy_server_check.sh <backup dir>` — all PASS, including "saved CA export batches unchanged,
   files byte-identical".
7. Owner checks: `POST_DEPLOY_CHECKLIST.md` (no test batch is generated in production).

## 4. Rollback and its limits

`bash tools/9_rollback.sh <backup dir>` — `index.html` first (back to 8d4902b0…), then Service, Workbook, Profile from
the backup. No database step; the dump is never restored for this rollback. **Limits:** a batch generated while P27
was live keeps its stored 44-column file and v3 version and still downloads as generated (that is the batch
immutability rule); new downloads go back to the 21-column v2 layout. The 60 new assets stay on disk, unreferenced.

## 5. Remaining limitations

* The CA has not yet test-imported the 44-column layout into Tally. Sheet name, date display, 2-dp display and
  first-row totals remain implementation defaults until then.
* AJ..AR exist only as column definitions; a reader that reports populated columns shows A..AI.
* Owner signed-in checks (preview, B0006 re-download) need a Super Admin login; not verifiable from the server alone.
* The known GST-package test failure stays until that separate package is decided.

## A. Approval wording (owner)

> **I approve deployment of P27_CA_EXPORT_TEMPLATE_LAYOUT_2026-10-13 to sadms.shop: the three backend files CaSalesExportProfile.php (fa7b6209), CaSalesExportWorkbook.php (f91c3f31) and CaSalesExportService.php (90b788fe), and the frontend build index.html 0d0b13e4. New CA / Tally exports use the CA's 44-column template layout with only the 21 existing fields filled; saved batches, including B0006, keep their original files. No migration. Backup first, backend before frontend, follow the package steps in order, stop and roll back on any failed check. Do not change coupgrade.com.**
