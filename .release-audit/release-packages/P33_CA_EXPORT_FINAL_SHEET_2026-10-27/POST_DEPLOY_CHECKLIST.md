# P33 — checks after deployment

The technical verification (tools/5, read-only) is not the owner's confirmation. Record each row in `DEPLOYMENT_LOG.md`, and
leave anything not actually done marked **pending**.

## A. Owner, signed in as Super Admin (desktop) — look only, nothing saved

| # | Check | Expected |
|---|---|---|
| A1 | CA / Tally Export page: banner and preview | the banner reads "Laid out like the client's final sheet (29 columns A–AC …)"; the preview shows the 29 headers A–AC in the sheet's order, starting "N of Recipient", "Party Name" |
| A2 | Preview a recent date range | invoice date shown as e.g. 01-Sep-26; amounts without padding zeros (1403, 2.5, 0); D/E/M/N/O empty; HSN and GST State Code shown where recorded |
| A3 | Export history: download an **existing** (pre-P33) batch | it downloads as before (44-column v3 file, unchanged) |
| A4 | Validation on a range with a known issue (e.g. missing GSTIN) | same warnings/errors as before; nothing silently dropped |

## B. Owner decision — generating a real batch (writes export history)

| # | Check | Expected |
|---|---|---|
| B1 | Only when the owner wants a real file: generate a batch for a small range | new batch labelled ca-sales-v4…; the file opens in Excel/Numbers with sheet "Sheet 1", empty grey row 1, red headers in row 2, data from row 3 |
| B2 | Compare it with the client's sheet side by side | same columns, widths and look; no sample rows; Total Invoice Value / Rounded off on each invoice's first row |

## C. CA (pending until done)

| # | Check | Expected |
|---|---|---|
| C1 | CA imports a v4 file into Tally | **pending** — Tally compatibility is not claimed until this succeeds; record any rejected column or format here |
| C2 | CA confirms: zero-padded dates (01-Sep-26), text for leading-zero HSN/state codes, first-row totals | **pending** |
