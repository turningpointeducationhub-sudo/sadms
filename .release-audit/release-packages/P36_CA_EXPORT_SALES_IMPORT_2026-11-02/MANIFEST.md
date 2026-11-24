# P36 — CA / Tally sales export laid out exactly like the CA's "SALES IMPORT (3).csv" (profile ca-sales-v5)

**Status: PACKAGED, NOT DEPLOYED. Requires the owner's exact approval (§A). Requires the deployed P28d + P29 + P29a + P29b +
P32 + P30 + P33 + P34 + P35 and nothing newer (§1).**

The client's final requirement (2026-11-02): match the attached "SALES IMPORT (3)(1).csv" exactly for all headers, column
positions and the corresponding available SADMS data. The client states that this file is byte-identical to "SALES IMPORT
(3).csv". The (3)(1) copy is not on the packaging machine; the reference used is `evidence/TEMPLATE_SALES_IMPORT_3.csv`
(sha256 5a073682…).

Scope:
* This changes the existing CA / Tally Export module only.
* It is not a direct Tally integration, and it is **not proven by a real Tally import**.
* coupgrade.com and the CRM are out of scope.
* The undeployed GST package (main tree) is **not** included.

## 1. Required baseline — the deployed P35 state (and nothing else)

Confirmed 2026-11-02 from `release-packages/DEPLOYMENT_LOG.md`: the last entry is P35 (2026-10-29 ~09:28Z, codex-crm-f4,
followed by a read-only rollback --check). No newer package exists.
* `work/P35_vehicle_plan_readiness/tree`: its `src/` equals P35's `EXPECTED_SRC_AFTER_P35.sha256` (107 files).
* Its web source with the P35 CA page rebuilds to the live index 056f2734 byte-for-byte (verified 2026-11-02).
* Tool 1 re-checks all of this freshly on the server.

| Item | Required live value |
|---|---|
| `src/` | the 107 PHP files of P35's `EXPECTED_SRC_AFTER_P35.sha256` (here `backend/EXPECTED_PRODUCTION_SRC.sha256`) |
| `src/Domain/CaSalesExportWorkbook.php` | P33 `4a604295e4ab3bb46746892284eeb9fe1372295651ae6136aedc8777ea3d9fc9` (replaced) |
| `src/Domain/CaSalesExportService.php` | P33 `96f6e85c2969f7138edfc788814052b50c6e806bb0eed67f51088249b90ceadc` (replaced) |
| `src/Domain/CaSalesExportProfile.php` | P33 `3d988195bef50706c471d421072caa9637c9745e32635f116a2343441b61bb7a` (replaced) |
| `src/routes.php` | P35 `bd196252fff9e83a744602c708634e12c9102707de461a5cc0557c2aefd64ed7` — **NOT changed by P36** |
| `public_html/index.html` | P35 `056f2734c1311163c3e35aa8b1fa61fc0e57935282b02e620818c9de9c17b87c` |
| `public_html/index.php` | P25 `52bb17d4…` (not touched) |
| `vendor/` phpoffice/phpspreadsheet | 5.9.0 (as tested; nothing in `vendor/` is changed) |
| Release backups | none newer than P35's `pre_p35_20261029_092757Z` (read-only `find -newer`) |
| Database | migration ledger 34; `ca_export_batches.profile_version` VARCHAR(60) holds the 59-character v5 label; the 14 columns the export reads for its new/checked values exist; P36 adds **no** migration and never writes |

## 2. Contents (only these change)

| Part | What | sha256 |
|---|---|---|
| `src/Domain/CaSalesExportWorkbook.php` | Headers in **row 1** (the v4 empty grey first row is gone), data from row 2; the 9 unnamed columns AJ–AR get a styled header cell with **no value** and styled empty data cells; column widths keyed by field; frozen pane B2. Formatting, cell types, date-as-text and formula-safety unchanged from v4 | `1f5e5aa359bf4595e7d490ac482fb13f4a310ca961e1cdd0d033b1a8147a1a1c` |
| `src/Domain/CaSalesExportService.php` | Reads `order_items.discount_percent`; fills **Stock Item Gst Rate** (the line's recorded rate) and **Discount** (the recorded line percentage, only when it agrees with the stored discount amount within 0.01; otherwise blank + new non-blocking warning `DISCOUNT_PERCENT_INCONSISTENT`). Selection, eligibility, every blocking validation rule (all `error` codes, cess blocking included), every existing warning, overlap, batch saving, history, permissions, tenant isolation and stored-bytes download are unchanged. The **only** validation change is that one added non-blocking warning: it never blocks or excludes an invoice (only `error` issues do) and only leaves the Discount cell empty | `78fd312939e57ff2d71bd6c53574055ef5c179d7202a1f091318bb79f10af876` |
| `src/Domain/CaSalesExportProfile.php` | The single column list used by **both** the preview and the file: 44 columns A–AR exactly as the CSV's header row (35 named + 9 unnamed); version `ca-sales-v5;cols=44;layout=ca-import;hdr=row1;inv=first_row`; per-column source notes | `76cceffbb992738e75142d59064b9dab0195dbf9ef288c570fa3bfae8995b389` |
| Frontend | build **`index.html` 7ee514a365927a39a70ff0e34cb9ae10044846b03545b3c8e7a01365b9b2cc4a**, 87 files. 67 new names come from the normal Vite hash cascade; 0 clashes (`frontend/NEW_ASSETS.txt`). Only `CaTallyExportPage.tsx` changed (`frontend/src_patches/`: banner "44 columns A–AR, headers in row 1", comment). Restoring only that file reproduces the live 056f2734 | `frontend/UPLOAD_FILES.sha256` |
| `routes.php`, controller, migration, dependency, data, GST/stock/payment code | **none** | — |

Diffs: `backend/patches/*.diff`, `frontend/src_patches/*.diff`, `evidence/test_diffs/*.diff`. Baseline copies: `backend/baseline/`.

## 3. Column mapping (v5; the CSV's 44 columns in its order; recorded facts only)

| Col | Header (exact) | Value | Cell |
|---|---|---|---|
| A | GSTIN/UIN of Recipient | buyer GSTIN frozen at issue. Legacy invoices use the current retailer GSTIN (`LEGACY_NO_BUYER_SNAPSHOT`). Empty + `GSTIN_MISSING` when unregistered | text |
| B | Party Name | name frozen at issue (legacy: current) | text |
| C | pcode | **blank** — the CA's Tally party code is not recorded; retailers.code is an app code, and no mapping exists | — |
| D | Add1 | address line 1 frozen at issue (legacy: current) | text |
| E | Add2 | **blank** — line 2 is not in the issue snapshot; today's master data would replace history | — |
| F | Add3 | **blank** — SADMS has no third line | — |
| G | City | frozen at issue (legacy: current) | text |
| H | Pin_Code | frozen at issue (legacy: current) | number unless a digit would be lost |
| I | P.O. No. | **blank** — no buyer PO number is recorded | — |
| J | P.O. Ddate | **blank** — no buyer PO date is recorded | — |
| K | Invoice Number | invoices.invoice_number | text |
| L | Invoice date | India business date frozen at issue, text dd-Mmm-yy ("01-Sep-26") | text |
| M | Total Invoice Value | invoices.total_amount, **first item row of each invoice only** | number |
| N | Place Of Supply (State) | GST-portal state name of O (empty + warning if unknown) | text |
| O | GST State Code | invoices.place_of_supply frozen at issue | number; 01–09 stay text |
| P / Q / R | Reverse Charge / Invoice Type / E-Commerce GSTIN | **blank** — not recorded; the sample's "N" / "RegularB2B" are not copied | — |
| S | Cess Amount | recorded line cess (genuine 0 stays 0). Non-zero cess stays **blocked** by `CESS_NOT_EXPORTABLE` | number |
| T | stock item name | order_items.product_name (Marathi/Unicode as stored) | text |
| U | Stock Item Gst Rate | order_items.tax_rate — the rate recorded on the line, not today's product rate | number |
| V / W / X | Qty / Unit / Item Rate | stored line values | number / text / number |
| Y | Discount | recorded line **percentage** (the CSV's samples are percentages: 10 × 325 × (1 − 0.285) = 2323.75). Blank + `DISCOUNT_PERCENT_INCONSISTENT` if it disagrees with the stored amount. An amount is never written here | number |
| Z | Taxable Value | order_items.taxable_amount (after discount) | number |
| AA | HSN | order_items.hsn_code captured at order time; empty + `HSN_MISSING` when none | number unless leading zero |
| AB / AD / AF | IGST / CGST / SGST Rate | line rate (inter-state) or half (intra-state); 0 for the unused side | number |
| AC / AE / AG | IGST / CGST / SGST Amt | stored line amounts, never recalculated | number |
| AH | Rounded off | invoices.round_off, first item row only | number |
| AI | HSN DESC | **blank** — no HSN description is recorded; the product name is not one, and the sample's 1/2 are not copied | — |
| AJ–AR | (no header) | **blank** — header cell present with no value, data cells present and empty; no invented label, no space | — |

Missing values are genuinely empty (no 0, N/A, dash or space); recorded zeros are numeric 0. There is one row per invoice
item. The file contains no sample rows, separator row, 1..44 guide row or totals row. The CSV is the reference; the
download stays **.xlsx** (sheet "Sheet 1").

## 4. Install order and intermediate states

Backend before frontend; **Workbook → Service → Profile** (Profile carries the version label).
* Every intermediate state either behaves as before or makes a CA export request fail **before** anything is saved. The
  workbook is built before the batch transaction, and a constant or method that is missing throws first.
* No state can save a batch labelled v5 with v4 content.
* Saved batches are never rebuilt: a download returns the stored bytes after a sha256 check. Old v1–v4 batches therefore
  re-download byte-identical throughout.
* The rollback runs in reverse (index.html first, then Profile → Service → Workbook).

## 5. Deployment (owner approval §A first) — on the server, from the staged package

```
cd ~/release_staging/P36_CA_EXPORT_SALES_IMPORT_2026-11-02
bash tools/1_preflight_readonly.sh                 # PREFLIGHT: ALL PASS — fresh, read-only. FAIL → stop (no backup, no rollback)
BK=$(bash tools/2_backup_before_release.sh)        # verified backup incl. the saved CA batch list — prints the backup dir
bash tools/3_install_backend.sh "$BK"              # Workbook, Service, Profile; routes.php unchanged; 6 routes 401 in 5
                                                   #   consecutive rounds (≤ 180 s) + read-only functional check (else exit 6)
bash tools/4_install_frontend.sh                   # new assets, index.html last (refuses unless live index is P35's)
bash tools/5_post_deploy_server_check.sh "$BK"     # SERVER CHECK: ALL PASS — run once, never re-run to obtain a pass
```

Upload and setup:
* Upload with `COPYFILE_DISABLE=1 tar | ssh sadms-hostinger` (umask 077), compare the archive sha256, then run `sha256sum -c SHA256SUMS`.
* Get an all-clear from the other active sessions before any ssh.
* The tools set every installed file to mode 644. No tool uses process substitution (the host has no /dev/fd).

Steps 3 and 5 run the **installed** code server-side for every company as its Super Admin, inside a READ ONLY transaction
(`tools/p36_check.php`, exactly 6 checks per company, fail-closed):
1. the profile version;
2. the 44 headers;
3. the layout of a workbook built from `prepare()` for the last 31 IST days: Sheet 1; headers in row 1 with AJ–AR holding no
   value; one row per line from row 2; nothing beyond AR;
4. every cell = `prepare()`, with Total Invoice Value and Taxable Value sums = the stored invoices;
5. every saved batch re-downloads byte-identical through the installed `file()` and matches the backup's list;
6. nothing written (batch / batch-invoice / audit counts unchanged).

`generate()` is never called on production by the tools. The owner's signed-in checks follow: `POST_DEPLOY_CHECKLIST.md`.

## 6. Rollback — `tools/9_rollback.sh <backup dir>` → exactly the deployed P35

* **Preflight fails → STOP**: nothing changed; no backup, no rollback.
* **A step fails after changes began →** run `bash tools/9_rollback.sh "$BK" --check` (read-only). Run
  `bash tools/9_rollback.sh "$BK"` only if the check passes. The guard refuses (exit 7, nothing changed) if:
  * a release backup newer than this one exists;
  * a live `src/` file is neither the P35 nor the P36 version (this also catches a changed routes.php);
  * a P35 file is missing;
  * `routes.php` is not bd196252;
  * the live `index.html` is neither P35's nor P36's.

  Never force a refused rollback. A partial P36 install is accepted.
* What the rollback does:
  1. restores P35 `index.html` first, then Profile, Service, Workbook;
  2. requires `src/` = the 107 P35 files;
  3. waits for the routes to answer 401 in 3 consecutive rounds;
  4. **moves its backup** to `~/sadms_release_backups/rolled_back/` (kept intact), so P35's own guarded rollback is not
     blocked.
* No data to undo. Batches generated while P36 was live stay saved as v5 and keep re-downloading byte-identical after a
  rollback (rehearsed).
* **Order once P36 is live: P36 → P35 → P34 → P33 → P30 → P32 → P29b → P29a → P29 → P28d.** P35's rollback refuses while
  P36's backup is the newest (rehearsed).

## 7. Verification (evidence in `evidence/`)

* **Backend `test_ca_sales_export.php`:** P36 **61 passed, 1 failed** on PHP 8.5 + MySQL 9.7 and on PHP 8.2 + MariaDB 11.8
  (strict sql_mode, READ COMMITTED). Baseline P35: 55 passed, 1 failed on both.
  * The one failure is the **known baseline failure**: "rate mismatch … one warning on INV-1: expected 1, got 0". It belongs
    to the undeployed GST package.
  * **New failures: none.**
* **`test_invoice_timestamp_timezone.php`** (PHP 8.2 + MariaDB): P36 **10 passed, 0 failed**; baseline P35: 8 passed,
  2 failed.
  * The 2 baseline failures were a stale test assertion: it expected the ISO date "2026-10-14", while the export writes
    "14-Oct-26" text since P33.
  * P36 corrects only the test assertion (`evidence/test_diffs/test_invoice_timestamp_timezone.php.diff`); product code
    is unchanged.
* **Discount end to end** (`verification_out/discount_end_to_end.txt`): ALL PASS. Orders were created through the real
  `OrderService::create` with 12.5 % / 7.5 % / 0 %, dispatched, then exported. Results:
  * Y = 12.5 / 7.5 / 0 as numbers;
  * no inconsistency warning;
  * the stored amount (37.50) is not exported;
  * nothing written.
* **Frontend:** vitest 101 files / **1132 passed**; `tsc --noEmit` clean; build → 7ee514a3.
* **Cross-version check** (`verification_out/cross_version_check.txt`, PHP 8.2 + MariaDB strict, synthetic): **28/28 PASS**.
  * Same eligible invoices, totals, exclusions, issues and overlaps as the deployed P35 code ("same validation issues per invoice and severity … nothing weakened, nothing added"; that data has no Discount mismatch, so the new warning does not occur). The new warning itself is covered by `test_ca_sales_export.php` (mismatch → blank Discount + warning, invoice still exported).
  * Every value v4 filled is identical in v5.
  * A genuine v4 batch made by the P35 code re-downloads byte-identical through P36.
  * All 44 headers equal the CSV, and all cells were recomputed independently from the DB.
* **Independent re-read** (`verification_out/reopen_stdlib_check.txt`): ALL PASS. The generated file was read with the
  Python standard library only (zip + XML) and checked against the CSV:
  * A1:AR, the headers, AJ–AR without values, data from row 2;
  * blanks really empty, zeros numeric, dates as text, leading zeros kept;
  * quotes, commas and Devanagari intact;
  * no sample constants.
* **Final exact-format sample** (synthetic): `review_sample_synthetic/REVIEW_SYNTHETIC_DATA_CA_Sales_Export_v5_exact_import_file.xlsx`
  (sha256 679f62f7…), plus a review workbook (READ ME / Export / Column mapping / CSV vs output).
* **Real-data review** (authorised P33 extract read in place, no new production access): ALL PASS. It is kept **locally
  only** and is **not** in this package.
* **Rehearsal** (`rehearsal_P36.log`): PHP 8.2 + MariaDB 11.8, strict, READ COMMITTED, no /dev/fd, own synthetic DB. Starts
  from the P35 state, with a v4 batch saved by the live code. Then:
  * refusals out of order;
  * 3 preflight STOPs: other frontend live, changed CA file, later backup;
  * deploy 1–5: ALL PASS (functional check 6/6, 528 cells);
  * the v4 batch is identical after deployment, and a new batch is v5;
  * P35's rollback refuses while P36 is live;
  * step 5 fails on an unreadable asset and on a tampered batch;
  * the rollback guards refuse (other frontend, newer backup, routes change);
  * the rollback returns `src/` to exactly P35, and P35's guard allows again;
  * both batches still download identically;
  * redeploy: ALL PASS; 90 files at mode 644.
* **Not done:** an actual import into the CA's Tally. Tally compatibility is **not** claimed until a real import
  succeeds. The column change alone does not prove the CA's import problem is fixed (see `POST_DEPLOY_CHECKLIST.md` C).

## A. Approval wording (the owner copies this exactly to authorise production)

> **I approve deployment of P36_CA_EXPORT_SALES_IMPORT_2026-11-02 (tools/_p36.sh sha256 d3c6e9e3af2628653b68691168eb3dab6a4c2e42cd3214f8770ab45814c4e895, tools/p36_check.php sha256 1b63dc32fa16656038d92a40313d6c74152a48a5555ca3da26bab640a81ca4fe) to sadms.shop on top of the deployed P28d + P29 + P29a + P29b + P32 + P30 + P33 + P34 + P35 state (src/ 107 files with routes.php bd196252fff9e83a744602c708634e12c9102707de461a5cc0557c2aefd64ed7, ledger 34, frontend index.html 056f2734c1311163c3e35aa8b1fa61fc0e57935282b02e620818c9de9c17b87c, and no later deployment), consisting of: the backend files (sha256, in this order) src/Domain/CaSalesExportWorkbook.php 1f5e5aa359bf4595e7d490ac482fb13f4a310ca961e1cdd0d033b1a8147a1a1c (replacing 4a604295e4ab3bb46746892284eeb9fe1372295651ae6136aedc8777ea3d9fc9); src/Domain/CaSalesExportService.php 78fd312939e57ff2d71bd6c53574055ef5c179d7202a1f091318bb79f10af876 (replacing 96f6e85c2969f7138edfc788814052b50c6e806bb0eed67f51088249b90ceadc); src/Domain/CaSalesExportProfile.php 76cceffbb992738e75142d59064b9dab0195dbf9ef288c570fa3bfae8995b389 (replacing 3d988195bef50706c471d421072caa9637c9745e32635f116a2343441b61bb7a); with routes.php unchanged; and the frontend build index.html sha256 7ee514a365927a39a70ff0e34cb9ae10044846b03545b3c8e7a01365b9b2cc4a — the CA / Tally sales export laid out exactly like the CA's SALES IMPORT CSV (profile ca-sales-v5: .xlsx, sheet "Sheet 1", the 44 columns A–AR with the 35 named headers and 9 unnamed columns in row 1 exactly as supplied, data from row 2, one row per invoice item, Total Invoice Value and Rounded off on the first item row of each invoice, Stock Item Gst Rate and the recorded Discount percentage added, columns without a recorded SADMS value left empty), for new export batches only, with saved batches still downloading byte-identical, no migration, no new dependency, no direct Tally integration, and no change to invoices, GST calculations, stock, payments, permissions, eligibility or blocking validation (every blocking error and existing warning unchanged; cess-bearing invoices stay blocked) or P28d/P29/P29a/P29b/P32/P30/P33/P34/P35 behaviour, the only validation addition being the documented non-blocking DISCOUNT_PERCENT_INCONSISTENT warning, which never blocks or excludes an invoice and only leaves that line's Discount cell empty, and without the undeployed GST package. Step 1 must confirm, read-only and fresh, the deployed state above; if it fails, stop without backup or rollback. Step 2 must complete and verify the backup; every installed file must be mode 644; step 3's and step 5's read-only functional checks must pass; step 5 must pass in full on its single run. If a step fails after changes began, run tools/9_rollback.sh --check first and roll back only if it passes; never force a refused rollback. Do not change coupgrade.com or the CRM. Tally import compatibility is not claimed until the CA's real import succeeds.**
