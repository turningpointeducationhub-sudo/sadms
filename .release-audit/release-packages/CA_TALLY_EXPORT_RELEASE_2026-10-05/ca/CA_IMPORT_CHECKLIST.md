# CA test-import checklist — `SYNTHETIC_SAMPLE_CA_Sales_Export_21col.xlsx`

**Status: CA test import pending.** Nothing has been imported into Tally yet. The file has only been generated and reopened in a spreadsheet tool, which does not prove Tally will accept it.

**Import into a test or scratch Tally company only, never the live company.** All data is synthetic, with party names starting "SAMPLE".

## Setup
- Use the CA's normal sales-import mapping, with sheet **Sales Import**, header row 1, and data from row 2.
- Create in the test company the ledgers and stock items the importer expects, or let the importer create them as it normally would:
  - Parties: **SAMPLE GANESH TRADERS** (GSTIN 27AAAAA1234A1ZO, Maharashtra) and **SAMPLE HUBLI CASTORS** (GSTIN 29BBBBB5678B1ZN, Karnataka).
  - Stock items: the 5 names in column I, including the Marathi names `साखर ५० किलो (SAMPLE)` and `शेंगदाणा तेल १ लिटर (SAMPLE, GST-inclusive)`.

## Check after import (tick each)
| # | Check | Expected |
|---|---|---|
| 1 | One voucher per invoice | **2 sales vouchers**: INV-2 (3 items) and INV-3 (2 items). Not 5 vouchers, and no item split into a separate voucher |
| 2 | Party matching | INV-2 is SAMPLE GANESH TRADERS (intra-state); INV-3 is SAMPLE HUBLI CASTORS (inter-state). GSTIN, address, city and PIN carried as shown |
| 3 | Product matching and Marathi names | All 5 stock items matched. The Devanagari names display correctly, not as `?` or boxes, and are not duplicated as new items |
| 4 | Quantities and rates | INV-2: 5 @ 200.00, 2 @ 118.00, 4 @ 25.00. INV-3: 10 @ 325.00, 4 @ 265.00 |
| 5 | Taxable values | INV-2: 900.00 / 200.00 / 100.00 (the first line is after a discount; the second line's 118.00 rate is GST-inclusive). INV-3: 2323.75 / 1060.00. Tally must keep these values and **not** recompute them as Qty × Rate |
| 6 | Tax amounts | INV-2 CGST = SGST: 81.00 / 18.00 / 2.50, total 101.50 each, IGST 0. INV-3 IGST: 418.28 / 190.80, total 609.08; CGST/SGST 0 |
| 7 | Invoice dates | INV-2 = 05-Sep-2026, INV-3 = 06-Sep-2026, with no day shift |
| 8 | Rounding | INV-2 round-off 0.00; INV-3 round-off **+0.17**, posted once, not repeated per item |
| 9 | Final totals | INV-2 = **1403.00**; INV-3 = **3993.00** (3992.83 + 0.17). Totals are not doubled by the blank cells on the second and later item rows |
| 10 | Rejections / partial import | Importer log shows 0 rejected rows and no voucher with missing items. If anything is rejected, note the invoice number, row number and exact message |

## Report back
- Result: **Pass** / **Fail**, with the importer's log or screenshots for any failed row.
- If anything needs changing, say which column (A–U) and what the importer expects: for example dates as text, a different sheet name, totals on every row, or a decimal format.
- The export will be treated as Tally-compatible only after this checklist passes.
