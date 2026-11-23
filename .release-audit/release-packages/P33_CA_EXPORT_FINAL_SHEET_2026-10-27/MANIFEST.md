# P33 — CA / Tally sales export laid out like the client's final sheet (profile ca-sales-v4)

**Status: PACKAGED, NOT DEPLOYED. Requires the owner's exact approval (§A). Requires the deployed P28d + P29 + P29a + P29b +
P32 + P30 and nothing newer (§1).** Client's final instruction (2026-10-27): follow the CA's supplied sheet ("ca final sheet
required by client.numbers", exported from Numbers to .xlsx) as-is, filled with verified SADMS invoice data. This changes the
existing CA / Tally Export module only. It is not a direct Tally integration, and **not yet proven by a real Tally
import**. coupgrade.com and the CRM are out of scope. The undeployed GST package (main tree) is **not** included.

## 1. Required baseline — the deployed P28d + P29 + P29a + P29b + P32 + P30 (and nothing else)

Confirmed 2026-10-27 from `release-packages/DEPLOYMENT_LOG.md` (last entry P30, 2026-10-26 04:00Z, codex-crm-81), and from
the other sessions' all-clears. `work/P30_native_language/tree` reproduces the live frontend byte-for-byte (index 34b59bd7),
and its `src/` equals P30's `EXPECTED_LIVE_SRC.sha256`. Tool 1 re-checks all of this freshly on the server.

| Item | Required live value |
|---|---|
| `src/` | the 104 PHP files of P30's `EXPECTED_LIVE_SRC.sha256` (= P32's after-list; here `backend/EXPECTED_PRODUCTION_SRC.sha256`) |
| `src/Domain/CaSalesExportWorkbook.php` | P27 `f91c3f3126eaa9ae21736ecc1fa26c31f909a09c362a29dab76347ffb9c0a78d` (replaced) |
| `src/Domain/CaSalesExportService.php` | P27 `90b788fe613bf8be4951264195e23800377cd9a5ec4f7dc96ffa71ada7b92065` (replaced) |
| `src/Domain/CaSalesExportProfile.php` | P27 `fa7b6209fb06c0f3ffe7d6645743a7a4194e7c63aac53c5b1f96191c694c4d7a` (replaced) |
| `src/routes.php` | `05dd55a220d8fd9131d2c8bc98a00de50bc014cfdca79be9be86c3c1f9f18b81` — **NOT changed by P33** |
| `public_html/index.html` | P30 `34b59bd76387c59aa2914aa2053989b698574f30865e08e1ea91df9c34a31f11` |
| `public_html/index.php` | P25 `52bb17d4…` (not touched) |
| `vendor/` phpoffice/phpspreadsheet | 5.9.0 (as tested; nothing in `vendor/` is changed) |
| Release backups | none newer than P30's `pre_p30_20261026_040002Z` (no later deployment; read-only `find -newer`, never modified) |
| Database | migration ledger 34; `ca_export_batches.profile_version` VARCHAR(60) holds the 58-character v4 label; P33 adds **no** migration and never writes |

## 2. Contents (only these change)

| Part | What | sha256 |
|---|---|---|
| `src/Domain/CaSalesExportWorkbook.php` | Writes the workbook formatted like the client's sheet: one worksheet "Sheet 1", gridlines off, first row and column A frozen; row 1 = the sheet's empty grey bordered row; row 2 = headers (Times Roman 11 bold red DD0706, text format); data from row 3 (Times Roman 11, A5A5A5 borders, darker line between A and B); column widths and row heights as in the sheet; margins, portrait 72 %, page-number footer. Cell types: text / General numbers / date as text "01-Sep-26" right-aligned / identifiers numeric unless that would drop a digit; missing values = styled cells with **no value**; formula-like text stays literal | `4a604295e4ab3bb46746892284eeb9fe1372295651ae6136aedc8777ea3d9fc9` |
| `src/Domain/CaSalesExportService.php` | Emits the sheet's representations (General: "1403.00" → 1403, "2.500" → 2.5, "0.00" → 0; date text dd-Mmm-yy) and the new columns (Place Of Supply (State), GST State Code, Cess Amount, HSN); one new non-blocking warning `PLACE_OF_SUPPLY_STATE_UNKNOWN`; reworded `PLACE_OF_SUPPLY_MISSING`, `HSN_MISSING`, `CESS_NOT_EXPORTABLE` (still blocking). Selection, eligibility, validation codes, overlap, batch saving, history and stored-bytes download are unchanged | `96f6e85c2969f7138edfc788814052b50c6e806bb0eed67f51088249b90ceadc` |
| `src/Domain/CaSalesExportProfile.php` | The single column list used by **both** the preview and the file: 29 columns A–AC, exact headers incl. "N of Recipient"; version `ca-sales-v4;cols=29;layout=ca-final;hdr=row2;inv=first_row`; template formatting constants; GST state list; per-column source notes | `3d988195bef50706c471d421072caa9637c9745e32635f116a2343441b61bb7a` |
| Frontend | build **`index.html` fd701dccedf3e6a4ce0e104b7b25243a2c8ee4144367b89ea3294808f2f84de5**, 84 files (65 new names, all from the normal Vite hash cascade, 0 clashes; `frontend/NEW_ASSETS.txt`); only `CaTallyExportPage.tsx` changed (`frontend/src_patches/`: banner wording, `code` column type, right-aligned date) | `frontend/UPLOAD_FILES.sha256` |
| `routes.php`, controller, migration, dependency, data, GST/stock/payment code | **none** | — |

Diffs: `backend/patches/*.diff`, `frontend/src_patches/*.diff`. Baseline copies: `backend/baseline/`.

## 3. Column mapping (v4; every column kept, in the sheet's order)

| Col | Header (exact) | Value | Cell |
|---|---|---|---|
| A | N of Recipient | buyer GSTIN frozen at issue; legacy invoices: current retailer GSTIN (flagged `LEGACY_NO_BUYER_SNAPSHOT`) — empty when unregistered | text |
| B | Party Name | shop name frozen at issue (legacy: current) | text |
| C | Add1 | delivery address line 1 frozen at issue (legacy: current) | text |
| D | Add2 | **blank** — line 2 is not in the issue snapshot; current master data would replace history | — |
| E | Add3 | **blank** — SADMS has no third line | — |
| F | City | frozen at issue (legacy: current) | text |
| G | Pin_Code | frozen at issue (legacy: current) | number (as the sheet) unless it would lose a digit |
| H | Invoice Number | invoices.invoice_number | text |
| I | Invoice date | India business date frozen at issue, text "dd-Mmm-yy" as the sheet ("22-Apr-25") | text, right |
| J | Total Invoice Value | invoices.total_amount, **first item row of each invoice** | number |
| K | Place Of Supply (State) | GST-portal state name of L (empty + warning for an unknown code) | text |
| L | GST State Code | invoices.place_of_supply, frozen when the invoice was raised | number unless leading zero (01–09 stay text) |
| M | Reverse Charge | **blank** — not recorded in SADMS; the sample's "N" is not copied | — |
| N | Invoice Type | **blank** — not recorded; the sample's "RegularB2B" is not copied | — |
| O | E-Commerce GSTIN | **blank** — not recorded | — |
| P | Cess Amount | line cess as stored, on every item row (genuine 0); an invoice with non-zero cess stays **blocked** by `CESS_NOT_EXPORTABLE` | number |
| Q | stock item name | order_items.product_name (Marathi/Unicode as stored) | text |
| R / S / T / U | Qty / Unit / Item Rate / Taxable Value | stored line values | number / text / number / number |
| V | HSN | order_items.hsn_code captured at order time; empty + `HSN_MISSING` when none | number unless leading zero (e.g. 07139010 stays text) |
| W / Y / AA | IGST / CGST / SGST Rate | line rate (inter-state) or half (intra-state); 0 for the unused side | number |
| X / Z / AB | IGST / CGST / SGST Amt | stored line amounts, never recalculated | number |
| AC | Rounded off | invoices.round_off, first item row only | number |

Missing optional values are genuinely empty (no 0, N/A, dash or space); real zeros are written as 0. No sample transaction,
no "Table 1" title, no totals row.

## 4. Template differences that remain (unavoidable or deliberate)

1. **Excluded by instruction:** Numbers' "Table 1" title row (merged A1:AC1 in the export) and the CA's 11 sample rows. So
   the sheet's empty row is row 1 and the headers are row 2 (in the Numbers export they are rows 2 and 3); the frozen pane
   is B2, which is the export's B3 shifted by that title row.
2. **Identifiers that would lose a digit stay text.** The sheet stores PIN, GST State Code and HSN as numbers. P33 does the
   same whenever the value is all digits without a leading zero (≤ 15 digits). An HSN such as 07139010 or a state code
   01–09 is written as text, so no leading zero is lost.
3. **Date day padding.** The sheet's dates are text "22-Apr-25"; every sample day has two digits. P33 writes "01-Sep-26"
   (zero-padded); whether the CA writes "1-Sep-26" cannot be told from the sample.
4. **Blank columns:** D, E, M, N, O have no recorded SADMS fact and stay empty on every row.
5. **Workbook metadata** (creator "SADMS", Numbers-specific theme/window size, paper size written explicitly as Letter =
   the default) is not part of the visible sheet and is not copied.
6. Total Invoice Value and Rounded off are on the first item row of each invoice (multi-item invoices); the sample only has
   single-item invoices, so it neither confirms nor contradicts this.

Verified equal to the template: sheet name, 29 headers and letters, column widths A–AC, row heights (20.25 / 26.55 / 13.35),
fonts, colours, fills, borders, alignment, number formats (0 differences over 10,507 style and 1,247 border comparisons on
the real-data review file; 2,970 / 319 on the synthetic file), gridlines off, frozen pane, margins, scale, footer.

## 5. Install order and intermediate states

Backend before frontend; **Workbook → Service → Profile** (Profile carries the version label). Every intermediate state
either behaves as before or makes a CA export request fail **before** anything is saved: the workbook is built before the
batch transaction, and a constant or method that is missing throws first. No state can save a batch labelled v4 with v3
content. Saved batches are never rebuilt (a download returns the stored bytes after a sha256 check), so old v1/v2/v3
batches re-download byte-identical throughout. The P30 page with the P33 backend shows the new columns (types are
display-only). The rollback runs in reverse (index.html first, then Profile → Service → Workbook) and is equally safe.

## 6. Deployment (owner approval §A first) — on the server, from the staged package

```
cd ~/release_staging/P33_CA_EXPORT_FINAL_SHEET_2026-10-27
bash tools/1_preflight_readonly.sh                 # PREFLIGHT: ALL PASS — fresh, read-only. FAIL → stop (no backup, no rollback)
BK=$(bash tools/2_backup_before_release.sh)        # verified backup incl. the saved CA batch list — prints the backup dir
bash tools/3_install_backend.sh "$BK"              # Workbook, Service, Profile; routes.php unchanged; 5 routes 401 in 5
                                                   #   consecutive rounds (≤ 180 s) + read-only functional check (else exit 6)
bash tools/4_install_frontend.sh                   # new assets, index.html last (refuses unless live index is P30's)
bash tools/5_post_deploy_server_check.sh "$BK"     # SERVER CHECK: ALL PASS — run once, never re-run to obtain a pass
```

Upload: `COPYFILE_DISABLE=1 tar | ssh sadms-hostinger` (umask 077), compare the archive sha256, then `sha256sum -c SHA256SUMS`.
Get an all-clear from the other sessions (codex-crm-22, -f8, -81, -97) before any ssh. The tools set every installed file to
mode 644. No tool uses process substitution (the host has no /dev/fd).

Steps 3 and 5 run the **installed** code server-side for every company as its Super Admin, inside a READ ONLY transaction
(`tools/p33_check.php`, exactly 6 checks per company, fail-closed):
1. the profile version;
2. the 29 headers;
3. the layout of a workbook built from `prepare()` for the last 31 IST days (Sheet 1, row 1 holds no value, headers in row 2,
   one row per line, nothing beyond AC);
4. every cell = `prepare()`, with Total Invoice Value and Taxable Value sums = the stored invoices;
5. every saved batch re-downloads byte-identical through the installed `file()` and matches the backup's list;
6. nothing written (batch / batch-invoice / audit counts unchanged).

`generate()` is never called on production by the tools. The owner's signed-in checks follow: `POST_DEPLOY_CHECKLIST.md`.

## 7. Rollback — `tools/9_rollback.sh <backup dir>` → exactly the deployed P30

* **Preflight fails → STOP**: nothing changed; no backup, no rollback.
* **A step fails after changes began →** `bash tools/9_rollback.sh "$BK" --check` (read-only), then `bash tools/9_rollback.sh "$BK"`
  only if the check passes. The guard refuses (exit 7, nothing changed) if:
  * a release backup newer than this one exists;
  * a live `src/` file is neither the P30 nor the P33 version;
  * a P30 file is missing;
  * `routes.php` is not 05dd55a2;
  * the live `index.html` is neither P30's nor P33's.

  Never force a refused rollback. A partial P33 install is accepted.
* The rollback restores P30 `index.html` first, then Profile, Service, Workbook. It requires `src/` = the 104 P30 files and
  waits for the routes to answer 401 in 3 consecutive rounds. It then **moves its backup** to
  `~/sadms_release_backups/rolled_back/` (kept intact), so P30's own guarded rollback is not blocked.
* No data to undo. Batches generated while P33 was live stay saved as v4 and keep re-downloading byte-identical after a
  rollback (rehearsed). New assets stay, unreferenced.
* **Order once P33 is live: P33 → P30 → P32 → P29b → P29a → P29 → P28d.** P30's rollback refuses while P33's backup is the
  newest (rehearsed).

## 8. Verification (evidence in `evidence/`)

* **Backend** `test_ca_sales_export.php`: **55 passed, 1 failed** on PHP 8.5.9 and PHP 8.2.33 (`test_ca_sales_export_php85.log`,
  `_php82.log`).
  * The one failure is the **known baseline failure**, not new: "rate mismatch: line saved at 18% while the product is now
    5% … expected 1, got 0". It belongs to the undeployed GST package and fails the same way on the untouched production
    tree.
  * **New failures: none.**
* **Frontend:** vitest 97 files / **1093 passed**; `tsc --noEmit` clean; production build (`VITE_API_URL=https://sadms.shop/api/v1`)
  → fd701dcc. The baseline tree rebuilds to the live 34b59bd7. Both trees share one toolchain and differ only in the CA page
  and its test.
* **Cross-version check** (`cross_version_check.log`, synthetic DB): ALL PASS. On the same data, the production code and P33
  agree on:
  * eligible invoices, rows (14), totals, exclusions and issue codes;
  * the 20 carried-over fields (by value).

  In the same run:
  * A genuine v3 batch made by the production code re-downloads byte-identical through P33 and keeps its version.
  * The output headers, sheet name and formatting equal the template.
  * All 319 cells were recomputed from the DB, and the column sums equal the stored invoice headers.
* **Real-data review** (owner-authorised read-only extract, 3 invoices / 43 rows, Marathi, no GSTIN / HSN): ALL PASS,
  1,247 cells. Kept **locally only** in `work/P33_ca_export_template_v4/review_sample_real_CONFIDENTIAL/`. It is **not** in
  this package.
* **Rehearsal** (`rehearsal_P33.log`, PHP 8.2 + MariaDB 11.8, no /dev/fd). Starts from P29a, then P29b → P32 → P30 with
  their own tools, and a v3 batch saved with the live code. Then:
  * refusals out of order;
  * 3 preflight STOPs: other frontend live, changed CA file (as if the GST package had gone live), later backup;
  * deploy: preflight, backup, backend + functional check, frontend, server check — ALL PASS;
  * the v3 batch is identical after deployment, and a new batch is v4;
  * P30's rollback refuses while P33 is live;
  * step 5 fails on an unreadable asset and on a tampered batch;
  * all 3 rollback guards refuse;
  * the rollback returns `src/` to exactly P30; P30's server check passes and its guard allows again; both batches still
    download identically;
  * redeploy: ALL PASS; 87 files at mode 644.
* **Not done:** an actual import into the CA's Tally. Tally compatibility is **not** claimed until a real import succeeds.

## A. Approval wording (the owner copies this exactly to authorise production)

> **I approve deployment of P33_CA_EXPORT_FINAL_SHEET_2026-10-27 (tools/_p33.sh sha256 1d5221114fbc844ffdc5c92f3bc5331f136d4973d84d65839ed4a2d40783e8ae, tools/p33_check.php sha256 5533d4f8b8496e66c8ad141d9e348629e36c863e0d60704f8a38dd8be233f180) to sadms.shop on top of the deployed P28d + P29 + P29a + P29b + P32 + P30 state (src/ 104 files with routes.php 05dd55a220d8fd9131d2c8bc98a00de50bc014cfdca79be9be86c3c1f9f18b81, ledger 34, frontend index.html 34b59bd76387c59aa2914aa2053989b698574f30865e08e1ea91df9c34a31f11, and no later deployment), consisting of: the backend files (sha256, in this order) src/Domain/CaSalesExportWorkbook.php 4a604295e4ab3bb46746892284eeb9fe1372295651ae6136aedc8777ea3d9fc9 (replacing f91c3f3126eaa9ae21736ecc1fa26c31f909a09c362a29dab76347ffb9c0a78d); src/Domain/CaSalesExportService.php 96f6e85c2969f7138edfc788814052b50c6e806bb0eed67f51088249b90ceadc (replacing 90b788fe613bf8be4951264195e23800377cd9a5ec4f7dc96ffa71ada7b92065); src/Domain/CaSalesExportProfile.php 3d988195bef50706c471d421072caa9637c9745e32635f116a2343441b61bb7a (replacing fa7b6209fb06c0f3ffe7d6645743a7a4194e7c63aac53c5b1f96191c694c4d7a); with routes.php unchanged; and the frontend build index.html sha256 fd701dccedf3e6a4ce0e104b7b25243a2c8ee4144367b89ea3294808f2f84de5 — the CA / Tally sales export laid out and formatted like the client's final sheet (profile ca-sales-v4: sheet "Sheet 1", row 1 empty, the 29 headers A–AC in row 2 exactly as supplied including "N of Recipient", data from row 3, Total Invoice Value and Rounded off on the first item row of each invoice, columns without a recorded SADMS value left empty), for new export batches only, with saved batches still downloading byte-identical, no migration, no new dependency, no direct Tally integration, and no change to invoices, GST calculations, stock, payments, permissions, eligibility or validation (cess-bearing invoices stay blocked), P28d/P29/P29a/P29b/P32/P30 behaviour, and without the undeployed GST package. Step 1 must confirm, read-only and fresh, the deployed state above; if it fails, stop without backup or rollback. Step 2 must complete and verify the backup; every installed file must be mode 644; step 3's and step 5's read-only functional checks must pass; step 5 must pass in full on its single run. If a step fails after changes began, run tools/9_rollback.sh --check first and roll back only if it passes; never force a refused rollback. Do not change coupgrade.com or the CRM.**
