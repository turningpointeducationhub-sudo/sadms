# P27 — owner checks after deployment (signed in as Super Admin)

Use genuine work only. Do not generate a test batch: a batch is a real export record and the next one should be made
only when the CA needs the next file.

| # | Check | Status |
|---|---|---|
| 1 | CA / Tally Export → choose a date range: the preview title reads "Preview — 44 columns"; headers run A · GSTIN/UIN of Recipient … AI · HSN DESC, then AJ … AR with no name; blank columns are empty. | PENDING |
| 2 | "Show column sources": profile `ca-sales-v3;cols=44;layout=ca-template;inv=first_row`; blank columns say "Left empty (CA template column)". | PENDING |
| 3 | Export history → B0006 → "Original file": the downloaded file is the 21-column file (A..U), sha256 b07d241b…0174f, identical to the copy on the Desktop. | PENDING |
| 4 | Filters, validation list, overlap warning and the Generate button behave as before (Generate stays disabled until errors are left out and any overlap is acknowledged). | PENDING |
| 5 | When the CA next needs a file: generate it as usual; it opens with sheet "Sales Import", 44 columns, values in the mapped columns. Send it to the CA for the Tally test import. | PENDING (when needed) |

If anything disagrees, note the batch number and the time (IST) and report it. Do not regenerate or edit a batch.
