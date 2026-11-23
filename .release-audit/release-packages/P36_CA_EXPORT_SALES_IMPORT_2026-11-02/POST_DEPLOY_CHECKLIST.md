# P36 — checks after deployment

The technical verification (tools/5, read-only) is not the owner's confirmation. Record each row in `DEPLOYMENT_LOG.md`, and
leave anything not actually done marked **pending**.

## A. Owner, signed in as Super Admin (desktop) — look only, nothing saved

| # | Check | Expected |
|---|---|---|
| A1 | CA / Tally Export page: banner and preview | the banner reads "Laid out like the CA's SALES IMPORT template (44 columns A–AR, headers in row 1; …)"; the preview shows the 44 columns A–AR in the CSV's order, starting "GSTIN/UIN of Recipient", "Party Name", "pcode"; AJ–AR show only their letters |
| A2 | Preview a recent date range | invoice date shown as e.g. 01-Sep-26; Stock Item Gst Rate filled; Discount shows the order's % (0 where none); pcode, Add2, Add3, P.O. No., P.O. Ddate, Reverse Charge, Invoice Type, E-Commerce GSTIN, HSN DESC and AJ–AR empty |
| A3 | Export history: download an **existing** (pre-P36) batch | it downloads as before (v4 / v3 file, unchanged) |
| A4 | Validation on a range with a known issue (e.g. missing GSTIN) | same blocking errors and existing warnings as before; nothing silently dropped. The only possible addition is the non-blocking warning DISCOUNT_PERCENT_INCONSISTENT (Discount cell empty on that line; the invoice is still exported) |

## B. Owner decision — generating a real batch (writes export history)

| # | Check | Expected |
|---|---|---|
| B1 | Only when the owner wants a real file: generate a batch for a small range | new batch labelled ca-sales-v5…; the file opens with sheet "Sheet 1", headers in row 1, data from row 2, 44 columns A–AR |
| B2 | Compare it with the CA's SALES IMPORT CSV side by side | same 44 headers in the same positions; no sample rows, separator or 1..44 guide row; Total Invoice Value / Rounded off on each invoice's first row |

## C. CA (pending until done)

| # | Check | Expected |
|---|---|---|
| C1 | CA imports a v5 file into Tally | **pending** — Tally compatibility is not claimed until this succeeds; record the importer's exact message and any rejected column, sheet or format here |
| C2 | CA confirms the open importer questions: .xlsx vs .csv, text dates "01-Sep-26", numeric vs text PIN/HSN/state code, Discount as %, Total Invoice Value on the first row only, GST-inclusive Item Rate | **pending** |
