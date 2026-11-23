# P27 — DEPLOYED 2026-10-13 (UTC and IST)

The owner authorised deployment on 2026-10-13 ("I authorise deployment of P27_CA_EXPORT_TEMPLATE_LAYOUT_2026-10-13 to
sadms.shop … Proceed with this layout-only release"), acknowledging that the CA has not yet test-imported the full
template.

**Result: SUCCESS.**
- No rollback was needed.
- No migration, no financial or business data changed, no batch created or marked imported.
- No GST-rounding or warning change. coupgrade.com and the CRM were not touched.

| Step | UTC | Result |
|---|---|---|
| Local package | 07:00 | 191/191 checksums OK |
| Live baseline, read-only | 07:00:16 | `src/` = `backend/EXPECTED_PRODUCTION_SRC.sha256` exactly (97 files, the P26 state); `public_html/index.php` 52bb17d4… (P25); `index.html` 8d4902b0… (P26); PHP 8.2.34; error log last written 2026-10-12 11:43:26 (before P26) |
| Upload | 07:02 | `~/release_staging/P27_CA_EXPORT_TEMPLATE_LAYOUT_2026-10-13/` (mode 700); 191/191 checksums OK on the server |
| Preflight | 07:03:29 | **ALL PASS**: 60 new assets, 0 clashes; ledger 30; 6 of 6 saved batch files match their stored checksums (all `ca-sales-v2;cols=21;inv=first_row`). Live PhpSpreadsheet 5.9.0, identical to the rehearsed copy |
| Backup | 07:04:31 | `~/sadms_release_backups/pre_p27_20261013_070431Z/` (mode 700): DB dump ("Dump completed", gzip OK, stderr empty), `src.tar.gz`, `replaced_files/` (the three baseline files), `index.html.bak_before_p27` (8d4902b0…), public_html checksum list, business counts, saved-batch fingerprints; BACKUP_SHA256SUMS OK |
| Backend | 07:04:49 | CaSalesExportProfile **fa7b6209…**, CaSalesExportWorkbook **f91c3f31…**, CaSalesExportService **90b788fe…**; staged, `php -l` clean, renamed back to back |
| Frontend | 07:04:55 | 60 assets added, 18 already identical, none overwritten; then `index.html` 8d4902b0… → **0d0b13e4…** |
| Server check | 07:05:02 | **ALL PASS**: only the three files changed; no leftovers; entry assets present; no public_html file removed; counts unchanged (orders 1,786, invoices 1,542, order_items 4,525, payments 5, credit_notes 0, batches 6, batch invoices 1,011, ledger 30); saved CA batches unchanged, files byte-identical (6 of 6) |
| Anonymous web | 07:05–07:12 | `/`, `/login`, `/ca-tally-export` serve 0d0b13e4…; **all 78 package assets** served with package hashes; all seven CA export routes, `/auth/me`, `/orders` and `/products` answer 401 without sign-in (see note) |
| Live verification, read-only | 07:14:45 | **ALL PASS** (`verify_live_p27_readonly.php`: installed code, READ ONLY DB transaction, no session, nothing stored): live profile = 44 template headers A..AR, 23 blank; B0001–B0006 stored checksums match; **B0006 = b07d241b…0174f** (the original 21-column file); B0006's 1,895 rows laid out by the live writer: 39,795 values under their matching CA headers with the same value, type and format, 0 cells in the 23 additional columns, AJ..AR width only, 823 invoices, total 2,151,681.46, round-off −8.10 unchanged; temporary files removed |
| Final health | 07:15:13 | deployed hashes as above; `/` and `/login` 200; no error log written since deployment; 6 batches, none marked CA-imported; ledger 30 |

**Notes on two non-product failures during verification (both fixed and re-run; neither touched production):**
* `web_checks.log` first showed 400 for every API route. A local shell quoting error sent "GET /api/…" as the HTTP
  method to `https://sadms.shop`, and the CDN rejected it. Those lines were removed. A direct request showed 401 with
  the normal security headers. The valid re-run is `web_checks_routes.log` (all 401).
* The first live verification reported 20,596 mismatches in the B0006 comparison
  (`7a_live_verification_readonly_script_bug.log`). The script held a PhpSpreadsheet cell object across another
  `getCell()` on the same sheet. Locally, with the B0006 file and the same installed code, the original script gave
  the identical 20,596 and the corrected one gave 0. The corrected script then passed on the server
  (`7b_live_verification_readonly.log`). Every other check in that run already passed.

**Known baseline limitation (not a passed test):** `test_ca_sales_export.php` "rate mismatch" fails on both P26 and P27
because it expects a warning that only the undeployed GST package adds (`evidence/known_failure_rate_mismatch_P26_vs_P27.txt`).

**Not verified by me (needs an authorised signed-in session; none was available, authentication was not bypassed):**
the on-screen preview, an actual download of B0006 through the app, and generation of one new batch. See
`POST_DEPLOY_CHECKLIST.md`.

**Rollback** (if ever needed): `bash tools/9_rollback.sh ~/sadms_release_backups/pre_p27_20261013_070431Z`. It restores
`index.html` (8d4902b0…) first, then Service, Workbook and Profile. There is no database step. Any batch generated
meanwhile keeps its stored 44-column file. The new assets stay on disk.

The staging copy is kept, mode 700, with the verification script. `SHA256SUMS` covers the package as uploaded;
`evidence/deployment/`, this log and the MANIFEST status line were added afterwards.
